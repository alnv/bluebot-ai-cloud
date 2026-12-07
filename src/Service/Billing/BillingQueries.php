<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Domain\Money\MicroCredits;
use App\Domain\Wallet\WalletType;
use App\Service\Ledger\ArchivedUsage;
use App\Service\Wallet\WalletService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Read models for wallets, ledger, lots, usage and reports (DBAL, cursor pagination by time-ordered UUIDv7 ids).
 */
final class BillingQueries
{
    private const DT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Connection $db,
        private readonly WalletService $wallets,
        private readonly ClockInterface $clock,
        private readonly ArchivedUsage $archived,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function walletList(string $customerId, bool $details): array
    {
        return [$this->wallet($customerId, WalletType::Prosearch, $details)];
    }

    /** @return array<string, mixed> */
    public function wallet(string $customerId, WalletType $type, bool $details): array
    {
        $w = $this->wallets->getWallet($customerId, $type);
        $data = [
            'object' => 'wallet',
            'type' => $type->value,
            'currency' => 'EUR',
            'balance' => MicroCredits::toDecimal($w['balance']),
            'reserved' => MicroCredits::toDecimal($w['reserved']),
            'available' => MicroCredits::toDecimal($w['balance'] - $w['reserved']),
            'balance_micro' => $w['balance'],
            'reserved_micro' => $w['reserved'],
            'available_micro' => $w['balance'] - $w['reserved'],
            'blocked' => $w['balance'] - $w['reserved'] <= 0,
        ];
        // Credit does not expire; the field stays for API compatibility.
        $data['next_expiry'] = null;
        if ($details) {
            $data['balance_after_last_topup'] = MicroCredits::toDecimal($w['balance_after_last_topup']);
            $data['last_topup_at'] = null !== $w['last_topup_at'] ? self::iso($w['last_topup_at']) : null;
            $data['threshold_notified_at'] = null !== $w['threshold_notified_at'] ? self::iso($w['threshold_notified_at']) : null;
            $data['lots'] = $this->lots($customerId, $type, false);
        }

        return $data;
    }

    /** @return list<array<string, mixed>> */
    public function lots(string $customerId, WalletType $type, bool $includeEmpty): array
    {
        $w = $this->wallets->getWallet($customerId, $type);
        $sql = 'SELECT * FROM credit_lot WHERE wallet_id = :w'.($includeEmpty ? '' : ' AND expired_at IS NULL AND remaining_amount > 0').' ORDER BY purchased_at, id';

        return array_map(static fn (array $l): array => [
            'id' => $l['id'],
            'object' => 'credit_lot',
            'source' => $l['source'],
            'topup_id' => $l['topup_id'],
            'original_amount' => MicroCredits::toDecimal((int) $l['original_amount']),
            'remaining_amount' => MicroCredits::toDecimal((int) $l['remaining_amount']),
            'purchased_at' => self::iso((string) $l['purchased_at']),
            'expires_at' => null !== $l['expires_at'] ? self::iso((string) $l['expires_at']) : null,
            'expired_at' => null !== $l['expired_at'] ? self::iso((string) $l['expired_at']) : null,
        ], $this->db->fetchAllAssociative($sql, ['w' => $w['id']]));
    }

    /**
     * Ledger entries, newest first. Usage bookings of archived months appear as one "usage_summary" entry per month and
     * model (from ledger_summary); its id is that of the newest booking it replaces, so the cursor order stays intact.
     *
     * @return array<string, mixed>
     */
    public function ledger(string $customerId, WalletType $type, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to, ?string $entryType, ?string $after, int $limit): array
    {
        $w = $this->wallets->getWallet($customerId, $type);
        $params = ['w' => $w['id']];
        $entries = 'SELECT id, type, amount, balance_after, reference_type, reference_id, metadata, created_at FROM ledger_entry WHERE wallet_id = :w';
        $summaries = "SELECT id, 'usage_summary' AS type, amount, balance_after, 'ledger_summary' AS reference_type, DATE_FORMAT(period_start, '%Y-%m') AS reference_id,
                        JSON_OBJECT('model', model, 'period', DATE_FORMAT(period_start, '%Y-%m'), 'entries', ledger_entries, 'prompt_tokens', prompt_tokens,
                                    'completion_tokens', completion_tokens, 'first_entry_at', DATE_FORMAT(first_entry_at, '%Y-%m-%dT%H:%i:%s+00:00')) AS metadata,
                        last_entry_at AS created_at
                      FROM ledger_summary WHERE wallet_id = :w";
        if (null !== $from) {
            $entries .= ' AND created_at >= :from';
            $summaries .= ' AND last_entry_at >= :from';
            $params['from'] = $from->format(self::DT);
        }
        if (null !== $to) {
            $entries .= ' AND created_at <= :to';
            $summaries .= ' AND first_entry_at <= :to';
            $params['to'] = $to->format(self::DT);
        }
        if (null !== $entryType && 'usage_summary' !== $entryType) {
            $entries .= ' AND type = :t';
            $params['t'] = $entryType;
        }
        if (null !== $after) {
            $entries .= ' AND id < :after';
            $summaries .= ' AND id < :after';
            $params['after'] = $after;
        }
        $parts = match ($entryType) {
            null => [$entries, $summaries],
            'usage_summary' => [$summaries],
            default => [$entries],
        };
        $rows = $this->db->fetchAllAssociative(
            \sprintf('SELECT * FROM (%s) x ORDER BY id DESC LIMIT %d', implode(' UNION ALL ', $parts), $limit + 1),
            $params,
        );

        return $this->page($rows, $limit, static fn (array $r): array => [
            'id' => $r['id'],
            'object' => 'ledger_entry',
            'type' => $r['type'],
            'amount' => MicroCredits::toDecimal((int) $r['amount']),
            'balance_after' => MicroCredits::toDecimal((int) $r['balance_after']),
            'amount_micro' => (int) $r['amount'],
            'reference' => ['type' => $r['reference_type'], 'id' => $r['reference_id']],
            'metadata' => json_decode((string) $r['metadata'], true),
            'created_at' => self::iso((string) $r['created_at']),
        ]);
    }

    /**
     * @param array{from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, model: ?string, api_key_id: ?string} $filters
     *
     * @return array<string, mixed>
     */
    public function usageList(string $customerId, array $filters, ?string $after, int $limit): array
    {
        $qb = $this->usageBase($customerId, $filters)->select('*')->orderBy('id', 'DESC')->setMaxResults($limit + 1);
        if (null !== $after) {
            $qb->andWhere('id < :after')->setParameter('after', $after);
        }

        return $this->page($qb->executeQuery()->fetchAllAssociative(), $limit, [self::class, 'usageArray']);
    }

    /** @return array<string, mixed>|null */
    public function usageRecord(string $customerId, string $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM usage_record WHERE id = :id AND customer_id = :c', ['id' => $id, 'c' => $customerId]);

        return false === $row ? null : self::usageArray($row);
    }

    /**
     * @param array{from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, model: ?string, api_key_id: ?string} $filters
     *
     * @return array<string, mixed>
     */
    public function usageAggregate(string $customerId, string $groupBy, array $filters): array
    {
        $expr = match ($groupBy) {
            'day' => 'DATE(created_at)',
            'month' => "DATE_FORMAT(created_at, '%Y-%m')",
            'model' => 'model',
            default => 'api_key_id',
        };
        $qb = $this->usageBase($customerId, $filters)
            ->select("$expr AS grp", 'COUNT(*) AS requests', 'SUM(CASE WHEN cost > 0 THEN 1 ELSE 0 END) AS billed_requests', 'SUM(prompt_tokens) AS prompt_tokens', 'SUM(completion_tokens) AS completion_tokens', 'SUM(total_tokens) AS total_tokens', 'SUM(cost) AS cost')
            ->groupBy('grp')->orderBy('grp', 'ASC');
        // Archived months only exist as monthly sums per model (no days, no API keys).
        $withArchive = \in_array($groupBy, ['month', 'model'], true) && null === $filters['api_key_id'];
        $boundary = $withArchive ? $this->archived->boundary() : null;
        if (null !== $boundary) {
            $qb->andWhere('created_at >= :boundary')->setParameter('boundary', $boundary);
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();
        if (null !== $boundary) {
            $rows = self::mergeGroups($rows, array_map(static fn (array $s): array => [
                'grp' => 'month' === $groupBy ? substr($s['period_start'], 0, 7) : $s['model'], 'requests' => $s['requests'], 'billed_requests' => $s['requests'], 'prompt_tokens' => $s['prompt_tokens'],
                'completion_tokens' => $s['completion_tokens'], 'total_tokens' => $s['prompt_tokens'] + $s['completion_tokens'], 'cost' => $s['spend'],
            ], $this->archived->summaries($filters['from'], $filters['to'], $customerId, $filters['model'])));
        }

        return [
            'object' => 'usage_aggregate',
            'group_by' => $groupBy,
            'data' => array_map(static fn (array $r): array => [
                $groupBy => $r['grp'],
                'requests' => (int) $r['requests'],
                'billed_requests' => (int) $r['billed_requests'],
                'prompt_tokens' => (int) $r['prompt_tokens'],
                'completion_tokens' => (int) $r['completion_tokens'],
                'total_tokens' => (int) $r['total_tokens'],
                'cost' => MicroCredits::toDecimal((int) $r['cost']),
            ], $rows),
        ];
    }

    /** @return array<string, mixed> */
    public function marginReport(string $groupBy, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): array
    {
        $expr = match ($groupBy) {
            'day' => 'DATE(created_at)',
            'month' => "DATE_FORMAT(created_at, '%Y-%m')",
            default => 'model',
        };
        $qb = $this->db->createQueryBuilder()
            ->select("$expr AS grp", 'COUNT(*) AS requests', 'SUM(prompt_tokens) AS prompt_tokens', 'SUM(completion_tokens) AS completion_tokens', 'SUM(cost) AS revenue', 'SUM(upstream_cost) AS purchase')
            ->from('usage_record')->where('cost > 0');
        $this->range($qb, $from, $to);
        // Archived months only exist as monthly sums per model: included for group_by month/model, not per day.
        $boundary = 'day' !== $groupBy ? $this->archived->boundary() : null;
        if (null !== $boundary) {
            $qb->andWhere('created_at >= :boundary')->setParameter('boundary', $boundary);
        }
        $rows = $qb->groupBy('grp')->orderBy('grp')->executeQuery()->fetchAllAssociative();
        if (null !== $boundary) {
            $rows = self::mergeGroups($rows, array_map(static fn (array $s): array => [
                'grp' => 'month' === $groupBy ? substr($s['period_start'], 0, 7) : $s['model'], 'requests' => $s['requests'], 'prompt_tokens' => $s['prompt_tokens'],
                'completion_tokens' => $s['completion_tokens'], 'revenue' => $s['spend'], 'purchase' => $s['ovh_cost'],
            ], $this->archived->summaries($from, $to)));
        }
        $totals = ['revenue' => 0, 'purchase' => 0];
        $data = [];
        foreach ($rows as $r) {
            $revenue = (int) $r['revenue'];
            $purchase = (int) $r['purchase'];
            $totals['revenue'] += $revenue;
            $totals['purchase'] += $purchase;
            $data[] = [
                $groupBy => $r['grp'],
                'requests' => (int) $r['requests'],
                'prompt_tokens' => (int) $r['prompt_tokens'],
                'completion_tokens' => (int) $r['completion_tokens'],
                'revenue' => MicroCredits::toDecimal($revenue),
                'purchase_cost' => MicroCredits::toDecimal($purchase),
                'margin' => MicroCredits::toDecimal($revenue - $purchase),
                'margin_percent' => $revenue > 0 ? round(($revenue - $purchase) * 100 / $revenue, 2) : null,
            ];
        }

        return [
            'object' => 'margin_report',
            'currency' => 'EUR',
            'note' => 'Net amounts, based on billed usage records (price snapshot at request time). Archived months are included as whole months from the monthly summaries (group_by month/model only).',
            'from' => $from?->format(\DATE_ATOM),
            'to' => $to?->format(\DATE_ATOM),
            'group_by' => $groupBy,
            'data' => $data,
            'totals' => [
                'revenue' => MicroCredits::toDecimal($totals['revenue']),
                'purchase_cost' => MicroCredits::toDecimal($totals['purchase']),
                'margin' => MicroCredits::toDecimal($totals['revenue'] - $totals['purchase']),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    public static function usageArray(array $r): array
    {
        return [
            'id' => $r['id'],
            'object' => 'usage_record',
            'model' => $r['model'],
            // This legacy field reports the inference operation, not the balance's wallet type.
            'wallet' => $r['wallet_type'],
            'api_key_id' => $r['api_key_id'],
            'status' => $r['status'],
            'stream' => (bool) $r['stream'],
            'prompt_tokens' => (int) $r['prompt_tokens'],
            'completion_tokens' => (int) $r['completion_tokens'],
            'total_tokens' => (int) $r['total_tokens'],
            'usage_estimated' => (bool) $r['usage_estimated'],
            'cost' => MicroCredits::toDecimal((int) $r['cost']),
            'cost_micro' => (int) $r['cost'],
            'prices' => json_decode((string) $r['price_snapshot'], true) ?: null,
            'request_id' => $r['request_id'],
            'upstream_request_id' => $r['upstream_request_id'],
            'latency_ms' => (int) $r['latency_ms'],
            'created_at' => self::iso((string) $r['created_at']),
        ];
    }

    /**
     * Adds archived summary rows to grouped report rows (same keys, summed per "grp").
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $extra
     *
     * @return list<array<string, mixed>>
     */
    private static function mergeGroups(array $rows, array $extra): array
    {
        $byGroup = [];
        foreach ([...$rows, ...$extra] as $r) {
            $key = (string) $r['grp'];
            if (!isset($byGroup[$key])) {
                $byGroup[$key] = $r;
                continue;
            }
            foreach ($r as $k => $v) {
                if ('grp' !== $k) {
                    $byGroup[$key][$k] = (int) $byGroup[$key][$k] + (int) $v;
                }
            }
        }
        ksort($byGroup, \SORT_STRING);

        return array_values($byGroup);
    }

    /** @param array{from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, model: ?string, api_key_id: ?string} $filters */
    private function usageBase(string $customerId, array $filters): \Doctrine\DBAL\Query\QueryBuilder
    {
        $qb = $this->db->createQueryBuilder()->from('usage_record')->where('customer_id = :c')->setParameter('c', $customerId);
        $this->range($qb, $filters['from'], $filters['to']);
        if (null !== $filters['model']) {
            $qb->andWhere('model = :m')->setParameter('m', $filters['model']);
        }
        if (null !== $filters['api_key_id']) {
            $qb->andWhere('api_key_id IN (:k)')->setParameter('k', explode(',', $filters['api_key_id']), ArrayParameterType::STRING);
        }

        return $qb;
    }

    private function range(\Doctrine\DBAL\Query\QueryBuilder $qb, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): void
    {
        if (null !== $from) {
            $qb->andWhere('created_at >= :from')->setParameter('from', $from->format(self::DT));
        }
        if (null !== $to) {
            $qb->andWhere('created_at <= :to')->setParameter('to', $to->format(self::DT));
        }
    }

    /**
     * @param list<array<string, mixed>>                           $rows
     * @param callable(array<string, mixed>): array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private function page(array $rows, int $limit, callable $map): array
    {
        $hasMore = \count($rows) > $limit;
        $rows = \array_slice($rows, 0, $limit);

        return [
            'object' => 'list',
            'data' => array_map($map, $rows),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore && [] !== $rows ? end($rows)['id'] : null,
        ];
    }

    private static function iso(string $dbDate): string
    {
        return (new \DateTimeImmutable($dbDate, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }
}
