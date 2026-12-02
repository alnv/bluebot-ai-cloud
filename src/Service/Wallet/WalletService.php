<?php

declare(strict_types=1);

namespace App\Service\Wallet;

use App\Domain\Wallet\FifoLotAllocator;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\LotBalance;
use App\Domain\Wallet\WalletType;
use App\Entity\Reservation;
use App\Message\CheckWalletThreshold;
use App\Service\Wallet\Dto\SettlementResult;
use App\Service\Wallet\Dto\UsageData;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * All money movements. Every balance change happens in the same DB transaction as its ledger entry.
 *
 * Invariant: wallet.balance = Σ credit_lot.remaining_amount (expired_at IS NULL) − debt, debt > 0 only if all lots are empty.
 * available = balance − reserved.
 */
final class WalletService
{
    private const DT = 'Y-m-d H:i:s';

    /**
     * @param array{expiry_months: int, reservation_ttl_seconds: int} $creditsConfig
     */
    public function __construct(
        private readonly Connection $db,
        private readonly FifoLotAllocator $allocator,
        private readonly ClockInterface $clock,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $billingLogger,
        private readonly array $creditsConfig,
    ) {
    }

    public function createWallets(string $customerId): void
    {
        $this->db->executeStatement(
            'INSERT IGNORE INTO wallet (id, customer_id, type, balance, reserved, balance_after_last_topup, created_at) VALUES (:id, :c, :t, 0, 0, 0, :now)',
            ['id' => Uuid::v7()->toRfc4122(), 'c' => $customerId, 't' => WalletType::Prosearch->value, 'now' => $this->now()],
        );
    }

    /** @return array{id: string, customer_id: string, type: string, balance: int, reserved: int, balance_after_last_topup: int, last_topup_at: ?string, threshold_notified_at: ?string, zero_notified_at: ?string} */
    public function getWallet(string $customerId, WalletType $type): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM wallet WHERE customer_id = :c AND type = :t', ['c' => $customerId, 't' => $type->value]);
        if (false === $row) {
            $this->createWallets($customerId);
            $row = $this->db->fetchAssociative('SELECT * FROM wallet WHERE customer_id = :c AND type = :t', ['c' => $customerId, 't' => $type->value]);
        }
        \assert(\is_array($row));

        return self::castWallet($row);
    }

    /** @return array<string, mixed> */
    public function getWalletById(string $walletId): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM wallet WHERE id = :id', ['id' => $walletId]);
        if (false === $row) {
            throw new \RuntimeException('Wallet not found.');
        }

        return self::castWallet($row);
    }

    /**
     * Atomically reserves $amount. Returns the reservation id or null if the available balance is insufficient.
     * No row lock is held after this method returns.
     */
    public function reserve(string $walletId, int $amount, ?string $apiKeyId, string $requestId): ?string
    {
        if ($amount < 0) {
            throw new \InvalidArgumentException('Reservation amount must not be negative.');
        }

        return $this->db->transactional(function (Connection $db) use ($walletId, $amount, $apiKeyId, $requestId): ?string {
            $affected = $db->executeStatement(
                'UPDATE wallet SET reserved = reserved + :a WHERE id = :w AND balance - reserved >= :a AND balance > 0',
                ['a' => $amount, 'w' => $walletId],
            );
            if (1 !== $affected) {
                return null;
            }
            $id = Uuid::v7()->toRfc4122();
            $now = $this->clock->now();
            $db->insert('reservation', [
                'id' => $id,
                'wallet_id' => $walletId,
                'api_key_id' => $apiKeyId,
                'amount' => $amount,
                'status' => Reservation::HELD,
                'request_id' => $requestId,
                'expires_at' => $now->modify(\sprintf('+%d seconds', $this->creditsConfig['reservation_ttl_seconds']))->format(self::DT),
                'created_at' => $now->format(self::DT),
            ]);

            return $id;
        });
    }

    /** Releases a held reservation (failed upstream request, orphan cleanup). Idempotent. */
    public function release(string $reservationId): bool
    {
        return $this->db->transactional(function (Connection $db) use ($reservationId): bool {
            $res = $db->fetchAssociative('SELECT * FROM reservation WHERE id = :id FOR UPDATE', ['id' => $reservationId]);
            if (false === $res || Reservation::HELD !== $res['status']) {
                return false;
            }
            $db->executeStatement('UPDATE wallet SET reserved = GREATEST(reserved - :a, 0) WHERE id = :w', ['a' => (int) $res['amount'], 'w' => $res['wallet_id']]);
            $db->executeStatement('UPDATE reservation SET status = :s, closed_at = :now WHERE id = :id', ['s' => Reservation::RELEASED, 'now' => $this->now(), 'id' => $reservationId]);

            return true;
        });
    }

    /**
     * Books the actual cost of a request, consumes lots FIFO by expiry, writes ledger + usage record, closes the reservation.
     * If the actual cost exceeds what the lots can cover (estimate too low), the shortfall becomes debt (negative balance).
     */
    public function settle(?string $reservationId, string $walletId, UsageData $usage): SettlementResult
    {
        $cost = $usage->cost->sell ?? 0;

        $result = $this->db->transactional(function (Connection $db) use ($reservationId, $walletId, $usage, $cost): SettlementResult {
            $reservedAmount = 0;
            if (null !== $reservationId) {
                $res = $db->fetchAssociative('SELECT * FROM reservation WHERE id = :id FOR UPDATE', ['id' => $reservationId]);
                if (false !== $res && Reservation::HELD === $res['status']) {
                    $reservedAmount = (int) $res['amount'];
                }
            }
            $wallet = $db->fetchAssociative('SELECT id, balance, reserved FROM wallet WHERE id = :id FOR UPDATE', ['id' => $walletId]);
            if (false === $wallet) {
                throw new \RuntimeException('Wallet not found.');
            }

            $ledgerId = null;
            $shortfall = 0;
            $balanceAfter = (int) $wallet['balance'];
            if ($cost > 0) {
                [$ledgerId, $balanceAfter, $shortfall] = $this->debitFifo($db, $walletId, (int) $wallet['balance'], $cost, LedgerType::Usage, 'usage', $usage->requestId, [
                    'model' => $usage->model,
                    // "embedding" or "text" (chat completions): lets clients label the service of a debit
                    'service' => $usage->walletType,
                    'prompt_tokens' => $usage->promptTokens,
                    'completion_tokens' => $usage->completionTokens,
                    'estimated' => $usage->usageEstimated,
                ]);
            }
            $db->executeStatement('UPDATE wallet SET reserved = GREATEST(reserved - :r, 0) WHERE id = :w', ['r' => $reservedAmount, 'w' => $walletId]);
            if (null !== $reservationId) {
                $db->executeStatement('UPDATE reservation SET status = :s, closed_at = :now WHERE id = :id AND status = :held', [
                    's' => Reservation::SETTLED, 'now' => $this->now(), 'id' => $reservationId, 'held' => Reservation::HELD,
                ]);
            }
            $usageId = $this->insertUsage($db, $usage, $ledgerId);
            $reservedAfter = max(0, (int) $wallet['reserved'] - $reservedAmount);

            return new SettlementResult($usageId, $ledgerId, $cost, $balanceAfter, $balanceAfter - $reservedAfter, $shortfall);
        });

        if ($result->shortfall > 0) {
            $this->billingLogger->warning('Usage exceeded covered credit; wallet went negative.', ['wallet_id' => $walletId, 'shortfall' => $result->shortfall, 'request_id' => $usage->requestId]);
        }
        if ($cost > 0) {
            $this->bus->dispatch(new CheckWalletThreshold($walletId));
        }

        return $result;
    }

    /** Usage record without charge (upstream errors, rate limits, …). */
    public function recordUncharged(UsageData $usage): string
    {
        return $this->insertUsage($this->db, $usage, null);
    }

    /**
     * Credits a new lot. For top-ups the 80 % trigger is reset and balance_after_last_topup is updated.
     * Existing debt (negative balance) is covered from the new lot first.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array{lot_id: string, ledger_id: string, balance_after: int}
     */
    public function credit(
        string $walletId,
        int $amount,
        LedgerType $type,
        string $source,
        ?string $topupId,
        string $referenceType,
        string $referenceId,
        array $metadata = [],
        ?\DateTimeImmutable $expiresAt = null,
    ): array {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Credit amount must be positive.');
        }
        $isTopup = LedgerType::Topup === $type;

        $result = $this->db->transactional(function (Connection $db) use ($walletId, $amount, $type, $source, $topupId, $referenceType, $referenceId, $metadata, $expiresAt, $isTopup): array {
            $wallet = $db->fetchAssociative('SELECT id, balance FROM wallet WHERE id = :id FOR UPDATE', ['id' => $walletId]);
            if (false === $wallet) {
                throw new \RuntimeException('Wallet not found.');
            }
            $balance = (int) $wallet['balance'];
            $debtCovered = $balance < 0 ? min(-$balance, $amount) : 0;
            $balanceAfter = $balance + $amount;
            $now = $this->clock->now();
            $expiresAt ??= $now->modify(\sprintf('+%d months', $this->creditsConfig['expiry_months']));

            $lotId = Uuid::v7()->toRfc4122();
            $db->insert('credit_lot', [
                'id' => $lotId,
                'wallet_id' => $walletId,
                'topup_id' => $topupId,
                'source' => $source,
                'original_amount' => $amount,
                'remaining_amount' => $amount - $debtCovered,
                'purchased_at' => $now->format(self::DT),
                'expires_at' => $expiresAt->format(self::DT),
                'reminders_sent' => '[]',
            ]);
            $ledgerId = $this->insertLedger($db, $walletId, $type, $amount, $balanceAfter, $referenceType, $referenceId, $metadata + ($debtCovered > 0 ? ['debt_settled' => $debtCovered] : []));
            if ($debtCovered > 0) {
                $this->insertConsumption($db, $ledgerId, $lotId, $debtCovered);
            }

            if ($isTopup) {
                $db->executeStatement(
                    'UPDATE wallet SET balance = :b, balance_after_last_topup = :b, last_topup_at = :now, threshold_notified_at = NULL, zero_notified_at = NULL WHERE id = :id',
                    ['b' => $balanceAfter, 'now' => $now->format(self::DT), 'id' => $walletId],
                );
            } else {
                $db->executeStatement('UPDATE wallet SET balance = :b WHERE id = :id', ['b' => $balanceAfter, 'id' => $walletId]);
            }

            return ['lot_id' => $lotId, 'ledger_id' => $ledgerId, 'balance_after' => $balanceAfter];
        });

        $this->billingLogger->info('Wallet credited.', ['wallet_id' => $walletId, 'type' => $type->value, 'amount' => $amount, 'reference' => $referenceType.':'.$referenceId]);

        return $result;
    }

    /**
     * Debits a refund/chargeback against a specific lot (or FIFO if $lotId is null). The balance may become negative.
     *
     * @param array<string, mixed> $metadata
     *
     * @return array{ledger_id: string, balance_after: int}
     */
    public function debit(string $walletId, int $amount, LedgerType $type, ?string $lotId, string $referenceType, string $referenceId, array $metadata = []): array
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Debit amount must be positive.');
        }

        $result = $this->db->transactional(function (Connection $db) use ($walletId, $amount, $type, $lotId, $referenceType, $referenceId, $metadata): array {
            $wallet = $db->fetchAssociative('SELECT id, balance FROM wallet WHERE id = :id FOR UPDATE', ['id' => $walletId]);
            if (false === $wallet) {
                throw new \RuntimeException('Wallet not found.');
            }
            $balance = (int) $wallet['balance'];

            if (null === $lotId) {
                [$ledgerId, $balanceAfter] = $this->debitFifo($db, $walletId, $balance, $amount, $type, $referenceType, $referenceId, $metadata);

                return ['ledger_id' => $ledgerId, 'balance_after' => $balanceAfter];
            }

            $lot = $db->fetchAssociative('SELECT id, remaining_amount, expired_at FROM credit_lot WHERE id = :id AND wallet_id = :w FOR UPDATE', ['id' => $lotId, 'w' => $walletId]);
            if (false === $lot) {
                throw new \RuntimeException('Credit lot not found.');
            }
            $take = null === $lot['expired_at'] ? min((int) $lot['remaining_amount'], $amount) : 0;
            $balanceAfter = $balance - $amount;
            $ledgerId = $this->insertLedger($db, $walletId, $type, -$amount, $balanceAfter, $referenceType, $referenceId, $metadata + ['lot_id' => $lotId, 'uncovered' => $amount - $take]);
            if ($take > 0) {
                $db->executeStatement('UPDATE credit_lot SET remaining_amount = remaining_amount - :t WHERE id = :id', ['t' => $take, 'id' => $lotId]);
                $this->insertConsumption($db, $ledgerId, $lotId, $take);
            }
            // Anything not covered by the refunded lot is taken from the other lots (keeps the invariant), rest becomes debt.
            $rest = $amount - $take;
            if ($rest > 0) {
                $lots = $this->lockLots($db, $walletId);
                $allocation = $this->allocator->allocate($lots, $rest);
                foreach ($allocation->parts as $otherLot => $part) {
                    $db->executeStatement('UPDATE credit_lot SET remaining_amount = remaining_amount - :t WHERE id = :id', ['t' => $part, 'id' => $otherLot]);
                    $this->insertConsumption($db, $ledgerId, $otherLot, $part);
                }
            }
            $db->executeStatement('UPDATE wallet SET balance = :b WHERE id = :id', ['b' => $balanceAfter, 'id' => $walletId]);

            return ['ledger_id' => $ledgerId, 'balance_after' => $balanceAfter];
        });

        $this->billingLogger->info('Wallet debited.', ['wallet_id' => $walletId, 'type' => $type->value, 'amount' => $amount, 'reference' => $referenceType.':'.$referenceId]);

        return $result;
    }

    /** Books the remaining amount of an expired lot as "expiry". Returns the expired amount. */
    public function expireLot(string $lotId): int
    {
        return $this->db->transactional(function (Connection $db) use ($lotId): int {
            $lot = $db->fetchAssociative('SELECT id, wallet_id FROM credit_lot WHERE id = :id', ['id' => $lotId]);
            if (false === $lot) {
                return 0;
            }
            // Lock order: wallet before lots (same as settle/debit) to avoid deadlocks.
            $wallet = $db->fetchAssociative('SELECT id, balance FROM wallet WHERE id = :id FOR UPDATE', ['id' => $lot['wallet_id']]);
            $lot = $db->fetchAssociative('SELECT * FROM credit_lot WHERE id = :id FOR UPDATE', ['id' => $lotId]);
            if (false === $wallet || false === $lot || null !== $lot['expired_at'] || $lot['expires_at'] > $this->now()) {
                return 0;
            }
            $amount = (int) $lot['remaining_amount'];
            $db->executeStatement('UPDATE credit_lot SET remaining_amount = 0, expired_at = :now WHERE id = :id', ['now' => $this->now(), 'id' => $lotId]);
            if ($amount > 0) {
                $balanceAfter = (int) $wallet['balance'] - $amount;
                $ledgerId = $this->insertLedger($db, (string) $wallet['id'], LedgerType::Expiry, -$amount, $balanceAfter, 'credit_lot', $lotId, ['expires_at' => $lot['expires_at']]);
                $this->insertConsumption($db, $ledgerId, $lotId, $amount);
                $db->executeStatement('UPDATE wallet SET balance = :b WHERE id = :id', ['b' => $balanceAfter, 'id' => $wallet['id']]);
            }

            return $amount;
        });
    }

    /** @return list<string> ids of lots that are due for expiry */
    public function findExpiredLotIds(int $limit = 500): array
    {
        /** @var list<string> */
        return $this->db->fetchFirstColumn(
            'SELECT id FROM credit_lot WHERE expired_at IS NULL AND expires_at <= :now ORDER BY expires_at LIMIT '.max(1, $limit),
            ['now' => $this->now()],
        );
    }

    /** Releases reservations whose TTL elapsed (e.g. after a crash). Returns the number of released reservations. */
    public function releaseOrphans(int $limit = 500): int
    {
        $ids = $this->db->fetchFirstColumn(
            'SELECT id FROM reservation WHERE status = :s AND expires_at < :now ORDER BY expires_at LIMIT '.max(1, $limit),
            ['s' => Reservation::HELD, 'now' => $this->now()],
        );
        $released = 0;
        foreach ($ids as $id) {
            if ($this->release((string) $id)) {
                ++$released;
            }
        }
        if ($released > 0) {
            $this->billingLogger->warning('Released orphaned reservations.', ['count' => $released]);
        }

        return $released;
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array{0: string, 1: int, 2: int} [ledgerId, balanceAfter, shortfall]
     */
    private function debitFifo(Connection $db, string $walletId, int $balance, int $amount, LedgerType $type, string $referenceType, string $referenceId, array $metadata): array
    {
        $lots = $this->lockLots($db, $walletId);
        $allocation = $this->allocator->allocate($lots, $amount);
        $balanceAfter = $balance - $amount;
        $ledgerId = $this->insertLedger($db, $walletId, $type, -$amount, $balanceAfter, $referenceType, $referenceId, $metadata + ($allocation->shortfall > 0 ? ['uncovered' => $allocation->shortfall] : []));
        foreach ($allocation->parts as $lotId => $part) {
            $db->executeStatement('UPDATE credit_lot SET remaining_amount = remaining_amount - :t WHERE id = :id', ['t' => $part, 'id' => $lotId]);
            $this->insertConsumption($db, $ledgerId, $lotId, $part);
        }
        $db->executeStatement('UPDATE wallet SET balance = :b WHERE id = :id', ['b' => $balanceAfter, 'id' => $walletId]);

        return [$ledgerId, $balanceAfter, $allocation->shortfall];
    }

    /** @return list<LotBalance> */
    private function lockLots(Connection $db, string $walletId): array
    {
        $rows = $db->fetchAllAssociative(
            'SELECT id, remaining_amount, expires_at FROM credit_lot WHERE wallet_id = :w AND expired_at IS NULL AND remaining_amount > 0 ORDER BY expires_at, id FOR UPDATE',
            ['w' => $walletId],
        );

        return array_map(static fn (array $r): LotBalance => new LotBalance((string) $r['id'], (int) $r['remaining_amount'], new \DateTimeImmutable((string) $r['expires_at'])), $rows);
    }

    /** @param array<string, mixed> $metadata */
    private function insertLedger(Connection $db, string $walletId, LedgerType $type, int $amount, int $balanceAfter, string $referenceType, string $referenceId, array $metadata): string
    {
        $id = Uuid::v7()->toRfc4122();
        $db->insert('ledger_entry', [
            'id' => $id,
            'wallet_id' => $walletId,
            'type' => $type->value,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'metadata' => json_encode($metadata, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES),
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    private function insertConsumption(Connection $db, string $ledgerId, string $lotId, int $amount): void
    {
        $db->insert('lot_consumption', ['id' => Uuid::v7()->toRfc4122(), 'ledger_entry_id' => $ledgerId, 'credit_lot_id' => $lotId, 'amount' => $amount]);
    }

    private function insertUsage(Connection $db, UsageData $u, ?string $ledgerId): string
    {
        $id = Uuid::v7()->toRfc4122();
        $db->insert('usage_record', [
            'id' => $id,
            'customer_id' => $u->customerId,
            'api_key_id' => $u->apiKeyId,
            'ledger_entry_id' => $ledgerId,
            'model' => $u->model,
            'upstream_model' => $u->upstreamModel,
            'wallet_type' => $u->walletType,
            'prompt_tokens' => $u->promptTokens,
            'completion_tokens' => $u->completionTokens,
            'total_tokens' => $u->promptTokens + $u->completionTokens,
            'usage_estimated' => $u->usageEstimated ? 1 : 0,
            'cost' => $u->cost->sell ?? 0,
            'upstream_cost' => $u->cost->purchase ?? 0,
            'price_snapshot' => json_encode($u->cost->priceSnapshot ?? new \stdClass(), \JSON_THROW_ON_ERROR),
            'upstream_request_id' => null !== $u->upstreamRequestId ? substr($u->upstreamRequestId, 0, 100) : null,
            'request_id' => $u->requestId,
            'latency_ms' => $u->latencyMs,
            'status' => $u->status,
            'stream' => $u->stream ? 1 : 0,
            'upstream_status' => $u->upstreamStatus,
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    private function now(): string
    {
        return $this->clock->now()->format(self::DT);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, customer_id: string, type: string, balance: int, reserved: int, balance_after_last_topup: int, last_topup_at: ?string, threshold_notified_at: ?string, zero_notified_at: ?string}
     */
    private static function castWallet(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'customer_id' => (string) $row['customer_id'],
            'type' => (string) $row['type'],
            'balance' => (int) $row['balance'],
            'reserved' => (int) $row['reserved'],
            'balance_after_last_topup' => (int) $row['balance_after_last_topup'],
            'last_topup_at' => null !== $row['last_topup_at'] ? (string) $row['last_topup_at'] : null,
            'threshold_notified_at' => null !== $row['threshold_notified_at'] ? (string) $row['threshold_notified_at'] : null,
            'zero_notified_at' => null !== $row['zero_notified_at'] ? (string) $row['zero_notified_at'] : null,
        ];
    }
}
