<?php

declare(strict_types=1);

namespace App\Service\Ledger;

use App\Entity\LedgerArchive;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Monthly ledger archive (PLAN-DB-OPTIMIERUNG.md, step 5).
 *
 * For every month older than the detail window, usage bookings (ledger_entry type "usage" with their lot_consumption
 * and usage_record rows) are
 *   1. exported to LEDGER_ARCHIVE_DIR/ledger-YYYY-MM.jsonl.gz (one JSON line per booking) and verified,
 *   2. summed per wallet and model into ledger_summary, the month is marked "exported" (same transaction),
 *   3. deleted in batches; then the month is "done".
 * A run that stops anywhere is resumed by the next run. Top-ups, refunds, chargebacks and adjustments stay as they are.
 * The delete triggers only accept deletions from this connection (@ledger_archive_connection) for exported months.
 */
final class LedgerArchiver
{
    private const DT = 'Y-m-d H:i:s';
    private const MONTH = 'Y-m-01';

    /** @param array{detail_months: int, file_retention_months: int, batch_size: int, dir: string} $archiveConfig */
    public function __construct(
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $billingLogger,
        private readonly array $archiveConfig,
    ) {
    }

    /** @return array<string, int> */
    public function archive(): array
    {
        $lock = $this->lockFactory->createLock('ledger-archive', 3600);
        if (!$lock->acquire()) {
            return ['skipped_locked' => 1];
        }
        try {
            $stats = ['months' => 0, 'ledger_entries' => 0, 'lot_consumptions' => 0, 'usage_records' => 0, 'deleted_ledger_entries' => 0];
            foreach ($this->pendingMonths() as $month => $status) {
                $start = new \DateTimeImmutable($month, new \DateTimeZone('UTC'));
                if (null === $status) {
                    foreach ($this->export($start) as $k => $n) {
                        $stats[$k] += $n;
                    }
                }
                $stats['deleted_ledger_entries'] += $this->deleteArchived($start);
                ++$stats['months'];
            }

            return $stats;
        } finally {
            $lock->release();
        }
    }

    /** Deletes archive files whose month is older than the file retention. The summaries stay. */
    public function purgeFiles(): int
    {
        $limit = $this->monthStart()->modify(\sprintf('-%d months', $this->archiveConfig['file_retention_months']));
        $deleted = 0;
        foreach ($this->db->fetchAllAssociative(
            'SELECT period_start, file FROM ledger_archive WHERE status = :done AND file IS NOT NULL AND file_deleted_at IS NULL AND period_start < :limit ORDER BY period_start',
            ['done' => LedgerArchive::DONE, 'limit' => $limit->format('Y-m-d')],
        ) as $row) {
            $path = $this->path((string) $row['file']);
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException(\sprintf('Could not delete archive file %s.', $path));
            }
            $this->db->executeStatement('UPDATE ledger_archive SET file_deleted_at = :now WHERE period_start = :p', ['now' => $this->clock->now()->format(self::DT), 'p' => $row['period_start']]);
            $this->billingLogger->info('Ledger archive file deleted.', ['period' => $row['period_start'], 'file' => $row['file']]);
            ++$deleted;
        }

        return $deleted;
    }

    public function path(string $file): string
    {
        return rtrim($this->archiveConfig['dir'], '/').'/'.$file;
    }

    /**
     * Months to process, oldest first: unfinished ones ("exported") and new ones up to the detail window.
     *
     * @return array<string, ?string> month start (Y-m-d) => current status (null = not exported yet)
     */
    private function pendingMonths(): array
    {
        $months = [];
        foreach ($this->db->fetchFirstColumn('SELECT period_start FROM ledger_archive WHERE status = :s ORDER BY period_start', ['s' => LedgerArchive::EXPORTED]) as $p) {
            $months[(string) $p] = LedgerArchive::EXPORTED;
        }

        $cutoff = $this->monthStart()->modify(\sprintf('-%d months', $this->archiveConfig['detail_months']));
        $last = $this->db->fetchOne('SELECT MAX(period_start) FROM ledger_archive');
        if (\is_string($last)) {
            $next = (new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->modify('+1 month');
        } else {
            $oldest = $this->db->fetchOne('SELECT MIN(created_at) FROM usage_record WHERE ledger_entry_id IS NOT NULL');
            if (!\is_string($oldest)) {
                return $months;
            }
            // A booking can be a second older than its usage record: start one day earlier.
            $next = new \DateTimeImmutable((new \DateTimeImmutable($oldest, new \DateTimeZone('UTC')))->modify('-1 day')->format(self::MONTH), new \DateTimeZone('UTC'));
        }
        for (; $next < $cutoff; $next = $next->modify('+1 month')) {
            $months[$next->format('Y-m-d')] ??= null;
        }

        return $months;
    }

    /** @return array{ledger_entries: int, lot_consumptions: int, usage_records: int} */
    private function export(\DateTimeImmutable $start): array
    {
        $end = $start->modify('+1 month');
        $dir = rtrim($this->archiveConfig['dir'], '/');
        if (!is_dir($dir) && !mkdir($dir, 0o750, true) && !is_dir($dir)) {
            throw new \RuntimeException(\sprintf('Could not create archive directory %s.', $dir));
        }
        $file = 'ledger-'.$start->format('Y-m').'.jsonl.gz';
        $tmp = $this->path($file).'.part';
        $gz = gzopen($tmp, 'wb6');
        if (false === $gz) {
            throw new \RuntimeException(\sprintf('Could not write %s.', $tmp));
        }

        $counts = ['ledger_entries' => 0, 'lot_consumptions' => 0, 'usage_records' => 0];
        /** @var array<string, array<string, mixed>> $sums */
        $sums = [];
        try {
            foreach ($this->db->fetchAllAssociative('SELECT id, customer_id FROM wallet ORDER BY id') as $wallet) {
                foreach ($this->bookings((string) $wallet['id'], $start, $end) as $rows) {
                    $ids = array_column($rows, 'id');
                    $consumptions = [];
                    foreach ($this->db->fetchAllAssociative('SELECT * FROM lot_consumption WHERE ledger_entry_id IN (:ids) ORDER BY id', ['ids' => $ids], ['ids' => ArrayParameterType::STRING]) as $c) {
                        $consumptions[$c['ledger_entry_id']][] = $c;
                    }
                    $usages = [];
                    foreach ($this->db->fetchAllAssociative('SELECT * FROM usage_record WHERE ledger_entry_id IN (:ids)', ['ids' => $ids], ['ids' => ArrayParameterType::STRING]) as $u) {
                        $usages[$u['ledger_entry_id']] = $u;
                    }
                    foreach ($rows as $row) {
                        $usage = $usages[$row['id']] ?? null;
                        $lots = $consumptions[$row['id']] ?? [];
                        gzwrite($gz, json_encode(['ledger_entry' => $row, 'lot_consumptions' => $lots, 'usage_record' => $usage], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n");
                        ++$counts['ledger_entries'];
                        $counts['lot_consumptions'] += \count($lots);
                        $counts['usage_records'] += null !== $usage ? 1 : 0;
                        self::addToSummary($sums, (string) $wallet['id'], (string) $wallet['customer_id'], $row, $usage);
                    }
                }
            }
        } finally {
            gzclose($gz);
        }

        $sha = null;
        if (0 === $counts['ledger_entries']) {
            unlink($tmp);
            $file = null;
        } else {
            if ($this->countLines($tmp) !== $counts['ledger_entries']) {
                throw new \RuntimeException(\sprintf('Archive file %s is incomplete.', $tmp));
            }
            $sha = (string) hash_file('sha256', $tmp);
            if (!rename($tmp, $this->path($file))) {
                throw new \RuntimeException(\sprintf('Could not move %s into place.', $tmp));
            }
        }

        $now = $this->clock->now()->format(self::DT);
        $this->db->transactional(function (Connection $db) use ($start, $sums, $file, $sha, $counts, $now): void {
            foreach ($sums as $s) {
                $db->insert('ledger_summary', [
                    'period_start' => $start->format('Y-m-d'),
                    'created_at' => $now,
                ] + $s);
            }
            $db->insert('ledger_archive', [
                'period_start' => $start->format('Y-m-d'),
                'status' => LedgerArchive::EXPORTED,
                'file' => $file,
                'sha256' => $sha,
                'exported_at' => $now,
            ] + $counts);
        });
        $this->billingLogger->info('Ledger month exported and summarised.', ['period' => $start->format('Y-m'), 'file' => $file] + $counts);

        return $counts;
    }

    /** Deletes the usage bookings of an exported month in batches, then marks it done. */
    private function deleteArchived(\DateTimeImmutable $start): int
    {
        $archive = $this->db->fetchAssociative('SELECT * FROM ledger_archive WHERE period_start = :p', ['p' => $start->format('Y-m-d')]);
        if (false === $archive || LedgerArchive::EXPORTED !== $archive['status']) {
            return 0;
        }
        if (null !== $archive['file']) {
            $path = $this->path((string) $archive['file']);
            if (!is_file($path) || hash_file('sha256', $path) !== $archive['sha256']) {
                throw new \RuntimeException(\sprintf('Archive file %s is missing or its checksum does not match; nothing was deleted.', $path));
            }
        }

        $end = $start->modify('+1 month');
        $batch = max(1, $this->archiveConfig['batch_size']);
        $deleted = 0;
        $this->db->executeStatement('SET @ledger_archive_connection = CONNECTION_ID()');
        try {
            foreach ($this->db->fetchFirstColumn('SELECT id FROM wallet ORDER BY id') as $walletId) {
                do {
                    $ids = $this->db->fetchFirstColumn(
                        \sprintf("SELECT id FROM ledger_entry WHERE wallet_id = :w AND type = 'usage' AND created_at >= :s AND created_at < :e LIMIT %d", $batch),
                        ['w' => $walletId, 's' => $start->format(self::DT), 'e' => $end->format(self::DT)],
                    );
                    if ([] === $ids) {
                        break;
                    }
                    $deleted += $this->db->transactional(static function (Connection $db) use ($ids): int {
                        $p = ['ids' => $ids];
                        $t = ['ids' => ArrayParameterType::STRING];
                        $db->executeStatement('DELETE FROM usage_record WHERE ledger_entry_id IN (:ids)', $p, $t);
                        $db->executeStatement('DELETE FROM lot_consumption WHERE ledger_entry_id IN (:ids)', $p, $t);

                        return (int) $db->executeStatement('DELETE FROM ledger_entry WHERE id IN (:ids)', $p, $t);
                    });
                } while (\count($ids) === $batch);
            }
        } finally {
            $this->db->executeStatement('SET @ledger_archive_connection = NULL');
        }

        $this->db->executeStatement('UPDATE ledger_archive SET status = :done, completed_at = :now WHERE period_start = :p', [
            'done' => LedgerArchive::DONE, 'now' => $this->clock->now()->format(self::DT), 'p' => $start->format('Y-m-d'),
        ]);
        $this->billingLogger->info('Archived ledger month deleted from the database.', ['period' => $start->format('Y-m'), 'ledger_entries' => $deleted]);

        return $deleted;
    }

    /**
     * Usage bookings of one wallet and month in chunks, ordered by time (index idx_ledger_wallet_created).
     *
     * @return \Generator<list<array<string, mixed>>>
     */
    private function bookings(string $walletId, \DateTimeImmutable $start, \DateTimeImmutable $end): \Generator
    {
        $batch = max(1, $this->archiveConfig['batch_size']);
        $params = ['w' => $walletId, 's' => $start->format(self::DT), 'e' => $end->format(self::DT)];
        $after = '';
        do {
            $rows = $this->db->fetchAllAssociative(
                \sprintf("SELECT * FROM ledger_entry WHERE wallet_id = :w AND type = 'usage' AND created_at >= :s AND created_at < :e%s ORDER BY created_at, id LIMIT %d", $after, $batch),
                $params,
            );
            if ([] !== $rows) {
                yield $rows;
                $last = end($rows);
                $after = ' AND (created_at > :lc OR (created_at = :lc AND id > :li))';
                $params['lc'] = $last['created_at'];
                $params['li'] = $last['id'];
            }
        } while (\count($rows) === $batch);
    }

    /**
     * @param array<string, array<string, mixed>> $sums
     * @param array<string, mixed>                $row
     * @param array<string, mixed>|null           $usage
     */
    private static function addToSummary(array &$sums, string $walletId, string $customerId, array $row, ?array $usage): void
    {
        $meta = json_decode((string) $row['metadata'], true);
        $meta = \is_array($meta) ? $meta : [];
        $model = (string) ($usage['model'] ?? $meta['model'] ?? 'unknown');
        $key = $walletId.'|'.$model;
        $sums[$key] ??= [
            // The summary takes over the id of its newest booking (deleted with the month): unique and it keeps the
            // ledger's time order for cursor pagination.
            'id' => $row['id'],
            'wallet_id' => $walletId, 'customer_id' => $customerId, 'model' => $model, 'ledger_entries' => 0, 'amount' => 0, 'balance_after' => 0,
            'prompt_tokens' => 0, 'completion_tokens' => 0, 'spend' => 0, 'ovh_cost' => 0, 'first_entry_at' => $row['created_at'], 'last_entry_at' => $row['created_at'],
        ];
        $s = &$sums[$key];
        ++$s['ledger_entries'];
        $s['amount'] += (int) $row['amount'];
        $s['balance_after'] = (int) $row['balance_after']; // rows come in time order: the last one wins
        $s['prompt_tokens'] += (int) ($usage['prompt_tokens'] ?? $meta['prompt_tokens'] ?? 0);
        $s['completion_tokens'] += (int) ($usage['completion_tokens'] ?? $meta['completion_tokens'] ?? 0);
        $s['spend'] += null !== $usage ? (int) $usage['cost'] : -(int) $row['amount'];
        $s['ovh_cost'] += (int) ($usage['upstream_cost'] ?? 0);
        $s['last_entry_at'] = $row['created_at'];
        $s['id'] = max($s['id'], $row['id']);
        unset($s);
    }

    private function countLines(string $gzFile): int
    {
        $gz = gzopen($gzFile, 'rb');
        if (false === $gz) {
            throw new \RuntimeException(\sprintf('Could not read %s.', $gzFile));
        }
        $lines = 0;
        try {
            while (false !== ($line = gzgets($gz))) {
                json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
                ++$lines;
            }
        } finally {
            gzclose($gz);
        }

        return $lines;
    }

    private function monthStart(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format(self::MONTH), new \DateTimeZone('UTC'));
    }
}
