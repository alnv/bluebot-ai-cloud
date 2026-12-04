<?php

declare(strict_types=1);

namespace App\Service\Maintenance;

use App\Service\Account\RegistrationService;
use App\Service\Idempotency\IdempotencyService;
use App\Service\Ledger\LedgerArchiver;
use App\Service\Wallet\WalletService;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Periodic jobs. Triggered by the Symfony Scheduler (messenger:consume scheduler_main) or by cron via app:jobs:run.
 */
final class JobRunner
{
    public const JOBS = ['release-orphans', 'purge', 'archive-ledger', 'purge-ledger-archive'];

    /** @param array{usage_records_days: int} $retentionConfig */
    public function __construct(
        private readonly WalletService $wallets,
        private readonly RegistrationService $registration,
        private readonly IdempotencyService $idempotency,
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly array $retentionConfig,
        #[Autowire(service: 'app.rate_limiter.cache')]
        private readonly CacheItemPoolInterface $rateLimiterCache,
        private readonly LedgerArchiver $ledgerArchiver,
    ) {
    }

    /** @return array<string, int> */
    public function run(string $job): array
    {
        $result = match ($job) {
            'release-orphans' => ['released' => $this->wallets->releaseOrphans()],
            'purge' => $this->purge(),
            'archive-ledger' => $this->ledgerArchiver->archive(),
            'purge-ledger-archive' => ['files_deleted' => $this->ledgerArchiver->purgeFiles()],
            default => throw new \InvalidArgumentException(\sprintf('Unknown job "%s". Available: %s', $job, implode(', ', self::JOBS))),
        };
        $this->logger->info('Job {job} finished.', ['job' => $job] + $result);

        return $result;
    }

    /** @return array<string, int> */
    private function purge(): array
    {
        $cutoff = $this->clock->now()->modify(\sprintf('-%d days', $this->retentionConfig['usage_records_days']))->format('Y-m-d H:i:s');

        return [
            'unverified_customers' => $this->registration->deleteUnverified(),
            'idempotency_records' => $this->idempotency->purge(),
            // Usage records that are referenced by a ledger entry stay as long as the ledger (bookkeeping); others are deleted.
            'usage_records' => (int) $this->db->executeStatement('DELETE FROM usage_record WHERE created_at < :c AND ledger_entry_id IS NULL', ['c' => $cutoff]),
            // Raw Paddle payloads contain personal data; keep them one year for audits.
            'paddle_events' => (int) $this->db->executeStatement('DELETE FROM paddle_event WHERE processed_at IS NOT NULL AND received_at < :c', ['c' => $this->clock->now()->modify('-365 days')->format('Y-m-d H:i:s')]),
            'reservations' => (int) $this->db->executeStatement("DELETE FROM reservation WHERE status <> 'held' AND created_at < :c", ['c' => $this->clock->now()->modify('-30 days')->format('Y-m-d H:i:s')]),
            // Database rate-limiter storage keeps expired rows until pruned (Redis expires keys itself).
            'rate_limiter_pruned' => $this->rateLimiterCache instanceof PruneableInterface && $this->rateLimiterCache->prune() ? 1 : 0,
        ];
    }
}
