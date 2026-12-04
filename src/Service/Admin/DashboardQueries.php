<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Domain\Money\Decimal;
use App\Domain\Pricing\ModelCatalog;
use App\Domain\Topup\TopupPackageCatalog;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\WalletType;
use App\Entity\Customer;
use App\Entity\Topup;
use App\Service\Ledger\ArchivedUsage;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Read model for the admin dashboard. All amounts are integer micro-credits (1 EUR = 10^6 µC), net.
 *
 * - deposits: completed Paddle top-ups minus refunds (by completion date)
 * - credits: manual admin adjustments (ledger type "adjustment", without wallet-merge markers)
 * - spend: billed usage (usage_record.cost, sell price incl. markup)
 * - ovh_cost: purchase price at OVH (usage_record.upstream_cost)
 * - factor_cost: ovh_cost × the model's currently configured markup factor (what spend should be)
 *
 * Archived months (ledger archive) come from ledger_summary and count as whole months when they overlap the period;
 * they only contain billed requests.
 */
final class DashboardQueries
{
    private const DT = 'Y-m-d H:i:s';
    private const PAID_TOPUP = [Topup::COMPLETED, Topup::REFUNDED, Topup::PARTIALLY_REFUNDED];

    public function __construct(
        private readonly Connection $db,
        private readonly ModelCatalog $models,
        private readonly TopupPackageCatalog $packages,
        private readonly ArchivedUsage $archived,
    ) {
    }

    /** @return array<string, mixed> */
    public function overview(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $range = ['from' => $from->format(self::DT), 'to' => $to->format(self::DT)];

        $customers = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT c.id, c.email, c.name, c.company_name, c.customer_type, c.status, c.created_at, w.balance, w.reserved
             FROM customer c LEFT JOIN wallet w ON w.customer_id = c.id AND w.type = :wt
             WHERE c.status <> :deleted ORDER BY c.created_at DESC',
            ['wt' => WalletType::Prosearch->value, 'deleted' => Customer::STATUS_DELETED],
        ) as $c) {
            $customers[$c['id']] = [
                'id' => $c['id'],
                'email' => $c['email'],
                'name' => $c['name'],
                'company_name' => $c['company_name'],
                'customer_type' => $c['customer_type'],
                'status' => $c['status'],
                'created_at' => self::iso((string) $c['created_at']),
                'balance' => (int) ($c['balance'] ?? 0),
                'reserved' => (int) ($c['reserved'] ?? 0),
                'topups' => 0,
                'deposits' => 0,
                'refunds' => 0,
                'credits' => 0,
            ] + self::emptyUsage() + ['last_usage_at' => null, 'products' => []];
        }

        // --- deposits (Paddle top-ups) ---
        $topupRows = $this->db->fetchAllAssociative(
            'SELECT customer_id, package_id, COUNT(*) AS n, SUM(amount) AS amount, SUM(refunded_amount) AS refunded
             FROM topup WHERE status IN (:st) AND completed_at BETWEEN :from AND :to
             GROUP BY customer_id, package_id',
            ['st' => self::PAID_TOPUP] + $range,
            ['st' => ArrayParameterType::STRING],
        );
        $packages = [];
        foreach ($this->packages->all() as $p) {
            $packages[$p->id] = ['id' => $p->id, 'amount_eur' => $p->amountEur, 'count' => 0, 'deposits' => 0, 'refunds' => 0];
        }
        foreach ($topupRows as $r) {
            $amount = (int) $r['amount'];
            $refunded = (int) $r['refunded'];
            if (isset($customers[$r['customer_id']])) {
                $customers[$r['customer_id']]['topups'] += (int) $r['n'];
                $customers[$r['customer_id']]['deposits'] += $amount - $refunded;
                $customers[$r['customer_id']]['refunds'] += $refunded;
            }
            $packages[$r['package_id']] ??= ['id' => $r['package_id'], 'amount_eur' => null, 'count' => 0, 'deposits' => 0, 'refunds' => 0];
            $packages[$r['package_id']]['count'] += (int) $r['n'];
            $packages[$r['package_id']]['deposits'] += $amount - $refunded;
            $packages[$r['package_id']]['refunds'] += $refunded;
        }

        // --- manual credits / corrections by the admin ---
        foreach ($this->db->fetchAllAssociative(
            'SELECT w.customer_id, SUM(l.amount) AS amount FROM ledger_entry l JOIN wallet w ON w.id = l.wallet_id
             WHERE l.type = :t AND (l.reference_type IS NULL OR l.reference_type <> :merge) AND l.created_at BETWEEN :from AND :to
             GROUP BY w.customer_id',
            ['t' => LedgerType::Adjustment->value, 'merge' => 'wallet_merge'] + $range,
        ) as $r) {
            if (isset($customers[$r['customer_id']])) {
                $customers[$r['customer_id']]['credits'] = (int) $r['amount'];
            }
        }

        // --- usage per customer and model (detail rows after the archive boundary + archived monthly sums) ---
        $products = [];
        $boundary = $this->archived->boundary();
        $usageRows = [];
        foreach ([...$this->db->fetchAllAssociative(
            'SELECT customer_id, model, COUNT(*) AS requests, SUM(CASE WHEN cost > 0 THEN 1 ELSE 0 END) AS billed_requests,
                    SUM(prompt_tokens) AS prompt_tokens, SUM(completion_tokens) AS completion_tokens,
                    SUM(cost) AS spend, SUM(upstream_cost) AS ovh_cost, MAX(created_at) AS last_at
             FROM usage_record WHERE created_at BETWEEN :from AND :to'.(null !== $boundary ? ' AND created_at >= :boundary' : '').'
             GROUP BY customer_id, model',
            $range + (null !== $boundary ? ['boundary' => $boundary] : []),
        ), ...array_map(static fn (array $x): array => [
            'customer_id' => $x['customer_id'], 'model' => $x['model'], 'requests' => $x['requests'], 'billed_requests' => $x['requests'],
            'prompt_tokens' => $x['prompt_tokens'], 'completion_tokens' => $x['completion_tokens'], 'spend' => $x['spend'], 'ovh_cost' => $x['ovh_cost'], 'last_at' => $x['last_entry_at'],
        ], null !== $boundary ? $this->archived->summaries($from, $to) : [])] as $r) {
            $key = $r['customer_id'].'|'.$r['model'];
            if (!isset($usageRows[$key])) {
                $usageRows[$key] = $r;
                continue;
            }
            foreach (['requests', 'billed_requests', 'prompt_tokens', 'completion_tokens', 'spend', 'ovh_cost'] as $k) {
                $usageRows[$key][$k] = (int) $usageRows[$key][$k] + (int) $r[$k];
            }
            $usageRows[$key]['last_at'] = max((string) $usageRows[$key]['last_at'], (string) $r['last_at']);
        }
        foreach ($usageRows as $r) {
            $usage = $this->usage($r);
            $products[$r['model']] ??= ['model' => $r['model']] + $this->modelInfo((string) $r['model']) + self::emptyUsage();
            self::addUsage($products[$r['model']], $usage);
            if (!isset($customers[$r['customer_id']])) {
                continue;
            }
            $c = &$customers[$r['customer_id']];
            self::addUsage($c, $usage);
            $c['products'][] = ['model' => $r['model']] + $usage;
            $last = self::iso((string) $r['last_at']);
            $c['last_usage_at'] = null === $c['last_usage_at'] || $last > $c['last_usage_at'] ? $last : $c['last_usage_at'];
            unset($c);
        }

        $totals = ['customers' => \count($customers), 'active_customers' => 0, 'topups' => 0, 'deposits' => 0, 'refunds' => 0, 'credits' => 0, 'balance' => 0] + self::emptyUsage();
        foreach ($customers as $c) {
            foreach (['topups', 'deposits', 'refunds', 'credits', 'balance'] as $k) {
                $totals[$k] += $c[$k];
            }
            self::addUsage($totals, $c);
            if ($c['requests'] > 0) {
                ++$totals['active_customers'];
            }
        }

        return [
            'currency' => $this->models->currency(),
            'unit' => 'micro',
            'from' => $from->format(\DATE_ATOM),
            'to' => $to->format(\DATE_ATOM),
            // Start of the first month with detail data; earlier months come from the monthly sums.
            'archived_until' => null !== $boundary ? self::iso($boundary) : null,
            'totals' => self::withMargin($totals),
            'customers' => array_values(array_map(static function (array $c): array {
                $c['products'] = array_map(self::withMargin(...), $c['products']);

                return self::withMargin($c);
            }, $customers)),
            'products' => array_values(array_map(self::withMargin(...), $products)),
            'packages' => array_values($packages),
        ];
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array{requests: int, billed_requests: int, prompt_tokens: int, completion_tokens: int, spend: int, ovh_cost: int, factor_cost: int}
     */
    private function usage(array $r): array
    {
        $ovh = (int) $r['ovh_cost'];
        $factor = $this->models->get((string) $r['model'])?->markupFactor;

        return [
            'requests' => (int) $r['requests'],
            'billed_requests' => (int) $r['billed_requests'],
            'prompt_tokens' => (int) $r['prompt_tokens'],
            'completion_tokens' => (int) $r['completion_tokens'],
            'spend' => (int) $r['spend'],
            'ovh_cost' => $ovh,
            // Unknown (removed) models: fall back to the billed amount.
            'factor_cost' => null !== $factor ? (int) Decimal::roundHalfUp(Decimal::mul((string) $ovh, $factor)) : (int) $r['spend'],
        ];
    }

    /** @return array{markup_factor: ?string, type: ?string, cost_input_per_1m: ?string, cost_output_per_1m: ?string, sell_input_per_1m: ?string, sell_output_per_1m: ?string} */
    private function modelInfo(string $model): array
    {
        $m = $this->models->get($model);

        return [
            'markup_factor' => $m?->markupFactor,
            'type' => $m?->type->value,
            'cost_input_per_1m' => $m?->costInputPer1m,
            'cost_output_per_1m' => $m?->costOutputPer1m,
            'sell_input_per_1m' => $m?->sellInputPer1m,
            'sell_output_per_1m' => $m?->sellOutputPer1m,
        ];
    }

    /** @return array{requests: int, billed_requests: int, prompt_tokens: int, completion_tokens: int, spend: int, ovh_cost: int, factor_cost: int} */
    private static function emptyUsage(): array
    {
        return ['requests' => 0, 'billed_requests' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'spend' => 0, 'ovh_cost' => 0, 'factor_cost' => 0];
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $usage
     */
    private static function addUsage(array &$target, array $usage): void
    {
        foreach (array_keys(self::emptyUsage()) as $k) {
            $target[$k] += $usage[$k];
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function withMargin(array $row): array
    {
        $row['margin'] = $row['spend'] - $row['ovh_cost'];
        $row['margin_percent'] = $row['spend'] > 0 ? round($row['margin'] * 100 / $row['spend'], 2) : null;
        $row['effective_factor'] = $row['ovh_cost'] > 0 ? round($row['spend'] / $row['ovh_cost'], 3) : null;

        return $row;
    }

    private static function iso(string $dbDate): string
    {
        return (new \DateTimeImmutable($dbDate, new \DateTimeZone('UTC')))->format(\DATE_ATOM);
    }
}
