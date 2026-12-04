<?php

declare(strict_types=1);

namespace App\Service\Ledger;

use Doctrine\DBAL\Connection;

/**
 * Read side of the ledger archive for reports. Archived months exist only as ledger_summary rows; everything from
 * boundary() on is read from usage_record. While a month is being deleted ("exported"), it already counts as archived,
 * so nothing is counted twice.
 */
final class ArchivedUsage
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** Start of the first month that is not archived ('Y-m-d H:i:s', UTC), or null if nothing is archived. */
    public function boundary(): ?string
    {
        $last = $this->db->fetchOne('SELECT MAX(period_start) FROM ledger_archive');

        return \is_string($last) ? (new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->modify('+1 month')->format('Y-m-d H:i:s') : null;
    }

    /**
     * Summary rows of all archived months that overlap [from, to] (whole months).
     *
     * @return list<array{period_start: string, wallet_id: string, customer_id: string, model: string, requests: int, amount: int, balance_after: int, prompt_tokens: int, completion_tokens: int, spend: int, ovh_cost: int, first_entry_at: string, last_entry_at: string}>
     */
    public function summaries(?\DateTimeImmutable $from, ?\DateTimeImmutable $to, ?string $customerId = null, ?string $model = null): array
    {
        $sql = 'SELECT period_start, wallet_id, customer_id, model, ledger_entries AS requests, amount, balance_after, prompt_tokens, completion_tokens, spend, ovh_cost, first_entry_at, last_entry_at FROM ledger_summary WHERE 1 = 1';
        $params = [];
        if (null !== $from) {
            $sql .= ' AND period_start >= :from';
            $params['from'] = $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-01');
        }
        if (null !== $to) {
            $sql .= ' AND period_start <= :to';
            $params['to'] = $to->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        }
        if (null !== $customerId) {
            $sql .= ' AND customer_id = :c';
            $params['c'] = $customerId;
        }
        if (null !== $model) {
            $sql .= ' AND model = :m';
            $params['m'] = $model;
        }

        return array_map(static fn (array $r): array => [
            'period_start' => (string) $r['period_start'],
            'wallet_id' => (string) $r['wallet_id'],
            'customer_id' => (string) $r['customer_id'],
            'model' => (string) $r['model'],
            'requests' => (int) $r['requests'],
            'amount' => (int) $r['amount'],
            'balance_after' => (int) $r['balance_after'],
            'prompt_tokens' => (int) $r['prompt_tokens'],
            'completion_tokens' => (int) $r['completion_tokens'],
            'spend' => (int) $r['spend'],
            'ovh_cost' => (int) $r['ovh_cost'],
            'first_entry_at' => (string) $r['first_entry_at'],
            'last_entry_at' => (string) $r['last_entry_at'],
        ], $this->db->fetchAllAssociative($sql.' ORDER BY period_start, customer_id, model', $params));
    }
}
