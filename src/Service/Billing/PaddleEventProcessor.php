<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Domain\Money\MicroCredits;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\WalletType;
use App\Entity\Topup;
use App\Message\CheckWalletThreshold;
use App\Service\Wallet\WalletService;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Applies verified Paddle webhook events. Idempotent: events are stored once (paddle_event PK) and
 * every booking is additionally guarded by the topup row lock + status / ledger reference checks.
 */
final class PaddleEventProcessor
{
    private const DT = 'Y-m-d H:i:s';

    /** @param array{prices_include_tax: bool} $paddleConfig */
    public function __construct(
        private readonly Connection $db,
        private readonly WalletService $wallets,
        private readonly ClockInterface $clock,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $billingLogger,
        private readonly array $paddleConfig,
    ) {
    }

    /** Stores a verified event. Returns the event id if new, '' for a duplicate delivery, null for an invalid payload. */
    public function store(string $rawBody): ?string
    {
        $event = json_decode($rawBody, true);
        if (!\is_array($event) || !isset($event['event_id'], $event['event_type']) || !\is_string($event['event_id'])) {
            return null;
        }
        $occurred = isset($event['occurred_at']) && \is_string($event['occurred_at']) ? new \DateTimeImmutable($event['occurred_at']) : null;
        $inserted = $this->db->executeStatement(
            'INSERT IGNORE INTO paddle_event (event_id, event_type, occurred_at, payload, received_at) VALUES (:id, :type, :occ, :payload, :now)',
            [
                'id' => substr($event['event_id'], 0, 64),
                'type' => substr((string) $event['event_type'], 0, 64),
                'occ' => $occurred?->setTimezone(new \DateTimeZone('UTC'))->format(self::DT),
                'payload' => $rawBody,
                'now' => $this->clock->now()->format(self::DT),
            ],
        );

        return 1 === $inserted ? $event['event_id'] : '';
    }

    public function process(string $eventId): void
    {
        $row = $this->db->fetchAssociative('SELECT * FROM paddle_event WHERE event_id = :id', ['id' => $eventId]);
        if (false === $row || null !== $row['processed_at']) {
            return;
        }
        $event = json_decode((string) $row['payload'], true, 512, \JSON_THROW_ON_ERROR);
        $data = \is_array($event['data'] ?? null) ? $event['data'] : [];
        $error = null;
        try {
            match ((string) $row['event_type']) {
                'transaction.completed' => $this->onTransactionCompleted($data),
                'transaction.canceled' => $this->markTopup($data, Topup::FAILED),
                'transaction.payment_failed' => $this->billingLogger->info('Paddle payment attempt failed.', ['transaction_id' => $data['id'] ?? null]),
                'adjustment.created', 'adjustment.updated' => $this->onAdjustment($data),
                default => null,
            };
        } catch (PaddleEventRejected $e) {
            $error = $e->getMessage();
            $this->billingLogger->critical('Paddle event rejected: {reason}', ['reason' => $error, 'event_id' => $eventId, 'event_type' => $row['event_type']]);
        }
        $this->db->executeStatement('UPDATE paddle_event SET processed_at = :now, error = :err WHERE event_id = :id', [
            'now' => $this->clock->now()->format(self::DT), 'err' => $error, 'id' => $eventId,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function onTransactionCompleted(array $data): void
    {
        $txnId = (string) ($data['id'] ?? '');
        $items = \is_array($data['items'] ?? null) ? $data['items'] : [];
        if (1 !== \count($items) || !\is_array($items[0] ?? null)) {
            throw new PaddleEventRejected(\sprintf('Transaction %s must contain exactly one item.', $txnId));
        }
        $item = $items[0];
        $priceId = (string) ($item['price']['id'] ?? $item['price_id'] ?? '');
        $quantity = $item['quantity'] ?? null;
        if (!\in_array($quantity, [1, '1'], true)) {
            throw new PaddleEventRejected(\sprintf('Transaction %s: expected quantity one.', $txnId));
        }
        if ('EUR' !== ($data['currency_code'] ?? null)) {
            throw new PaddleEventRejected(\sprintf('Transaction %s: unexpected currency.', $txnId));
        }
        $totals = \is_array($data['details']['totals'] ?? null) ? $data['details']['totals'] : [];
        $paidNet = (string) ($this->paddleConfig['prices_include_tax'] ? ($totals['total'] ?? '') : ($totals['subtotal'] ?? ''));

        $this->db->transactional(function (Connection $db) use ($txnId, $data, $priceId, $paidNet): void {
            $topup = $db->fetchAssociative('SELECT t.*, c.paddle_customer_id FROM topup t JOIN customer c ON c.id = t.customer_id WHERE t.paddle_transaction_id = :txn FOR UPDATE', ['txn' => $txnId]);
            if (false === $topup) {
                throw new PaddleEventRejected(\sprintf('Transaction %s has no matching top-up.', $txnId));
            }
            // Validate against the checkout snapshot, even after a Paddle price is retired or replaced.
            if ('' === $priceId || $priceId !== $topup['price_id']) {
                throw new PaddleEventRejected(\sprintf('Transaction %s: price does not match top-up %s.', $txnId, $topup['id']));
            }
            if (!ctype_digit($paidNet) || MicroCredits::fromMinorUnits($paidNet) !== (int) $topup['amount']) {
                throw new PaddleEventRejected(\sprintf('Transaction %s: paid amount does not match top-up %s.', $txnId, $topup['id']));
            }
            if (Topup::PENDING !== $topup['status'] && Topup::FAILED !== $topup['status']) {
                return; // already credited
            }
            $customData = \is_array($data['custom_data'] ?? null) ? $data['custom_data'] : [];
            // Check the original identifier before mapping legacy wallets to ProSearch.
            if ((isset($customData['topup_id']) && $customData['topup_id'] !== $topup['id'])
                || (\array_key_exists('wallet_type', $customData) && $customData['wallet_type'] !== $topup['wallet_type'])) {
                throw new PaddleEventRejected(\sprintf('Transaction %s does not match top-up %s.', $txnId, $topup['id']));
            }
            if (null !== $topup['paddle_customer_id'] && isset($data['customer_id']) && $data['customer_id'] !== $topup['paddle_customer_id']) {
                throw new PaddleEventRejected(\sprintf('Transaction %s belongs to another Paddle customer.', $txnId));
            }
            $wallet = $this->wallets->getWallet((string) $topup['customer_id'], $this->snapshotWalletType((string) $topup['wallet_type'], (string) $topup['id']));
            $credit = $this->wallets->credit($wallet['id'], (int) $topup['amount'], LedgerType::Topup, 'topup', (string) $topup['id'], 'paddle_transaction', $txnId, ['package_id' => $topup['package_id']]);
            $db->executeStatement('UPDATE topup SET status = :s, completed_at = :now, credit_lot_id = :lot WHERE id = :id', [
                's' => Topup::COMPLETED, 'now' => $this->clock->now()->format(self::DT), 'lot' => $credit['lot_id'], 'id' => $topup['id'],
            ]);
        });
    }

    /** @param array<string, mixed> $data */
    private function onAdjustment(array $data): void
    {
        $action = (string) ($data['action'] ?? '');
        $status = (string) ($data['status'] ?? '');
        $adjId = (string) ($data['id'] ?? '');
        $txnId = (string) ($data['transaction_id'] ?? '');
        if (!\in_array($action, ['refund', 'chargeback', 'chargeback_reverse'], true)) {
            $this->billingLogger->info('Ignoring Paddle adjustment action {action}.', ['action' => $action, 'adjustment_id' => $adjId]);

            return;
        }
        if ('approved' !== $status) {
            return; // refunds are pending_approval first; book only once approved
        }
        $totals = \is_array($data['totals'] ?? null) ? $data['totals'] : [];
        $net = (string) ($this->paddleConfig['prices_include_tax'] ? ($totals['total'] ?? '') : ($totals['subtotal'] ?? ''));
        if (!ctype_digit($net) || '0' === $net) {
            throw new PaddleEventRejected(\sprintf('Adjustment %s has no valid amount.', $adjId));
        }
        $amount = MicroCredits::fromMinorUnits($net);

        $walletId = $this->db->transactional(function (Connection $db) use ($action, $adjId, $txnId, $amount): ?string {
            $topup = $db->fetchAssociative('SELECT * FROM topup WHERE paddle_transaction_id = :txn FOR UPDATE', ['txn' => $txnId]);
            if (false === $topup) {
                throw new PaddleEventRejected(\sprintf('Adjustment %s: unknown transaction %s.', $adjId, $txnId));
            }
            $already = $db->fetchOne('SELECT 1 FROM ledger_entry WHERE reference_type = :rt AND reference_id = :rid', ['rt' => 'paddle_adjustment', 'rid' => $adjId]);
            if (false !== $already) {
                return null;
            }
            if (Topup::PENDING === $topup['status'] || Topup::FAILED === $topup['status'] || null === $topup['credit_lot_id']) {
                throw new PaddleEventRejected(\sprintf('Adjustment %s for a top-up that was never credited.', $adjId));
            }
            $wallet = $this->wallets->getWallet((string) $topup['customer_id'], $this->snapshotWalletType((string) $topup['wallet_type'], (string) $topup['id']));
            $refunded = (int) $topup['refunded_amount'];
            $meta = ['adjustment_action' => $action, 'transaction_id' => $txnId];

            if ('chargeback_reverse' === $action) {
                $amount = min($amount, $refunded);
                if ($amount <= 0) {
                    return null;
                }
                $lotExpiry = $db->fetchOne('SELECT expires_at FROM credit_lot WHERE id = :id', ['id' => $topup['credit_lot_id']]);
                $expiresAt = \is_string($lotExpiry) ? new \DateTimeImmutable($lotExpiry) : null;
                if (null !== $expiresAt && $expiresAt <= $this->clock->now()) {
                    $expiresAt = $this->clock->now()->modify('+1 day');
                }
                $this->wallets->credit($wallet['id'], $amount, LedgerType::ChargebackReverse, 'adjustment', (string) $topup['id'], 'paddle_adjustment', $adjId, $meta, $expiresAt);
                $refunded -= $amount;
            } else {
                $amount = min($amount, (int) $topup['amount'] - $refunded);
                if ($amount <= 0) {
                    return null;
                }
                $type = 'refund' === $action ? LedgerType::Refund : LedgerType::Chargeback;
                $this->wallets->debit($wallet['id'], $amount, $type, (string) $topup['credit_lot_id'], 'paddle_adjustment', $adjId, $meta);
                $refunded += $amount;
            }
            $newStatus = 0 === $refunded ? Topup::COMPLETED : ($refunded >= (int) $topup['amount'] ? Topup::REFUNDED : Topup::PARTIALLY_REFUNDED);
            $db->executeStatement('UPDATE topup SET refunded_amount = :r, status = :s WHERE id = :id', ['r' => $refunded, 's' => $newStatus, 'id' => $topup['id']]);

            return $wallet['id'];
        });
        if (null !== $walletId) {
            $this->bus->dispatch(new CheckWalletThreshold($walletId));
        }
    }

    private function snapshotWalletType(string $identifier, string $topupId): WalletType
    {
        return WalletType::fromIdentifier($identifier)
            ?? throw new PaddleEventRejected(\sprintf('Top-up %s has an unknown wallet type.', $topupId));
    }

    /** @param array<string, mixed> $data */
    private function markTopup(array $data, string $status): void
    {
        $this->db->executeStatement('UPDATE topup SET status = :s WHERE paddle_transaction_id = :txn AND status = :pending', [
            's' => $status, 'txn' => (string) ($data['id'] ?? ''), 'pending' => Topup::PENDING,
        ]);
    }
}
