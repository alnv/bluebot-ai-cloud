<?php

declare(strict_types=1);

namespace App\Service\Maintenance;

use App\Service\Account\RegistrationService;
use App\Service\Idempotency\IdempotencyService;
use App\Service\Notification\NotificationService;
use App\Service\Wallet\WalletService;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Periodic jobs. Triggered by the Symfony Scheduler (messenger:consume scheduler_main) or by cron via app:jobs:run.
 */
final class JobRunner
{
    public const JOBS = ['release-orphans', 'expire-lots', 'expiry-reminders', 'purge'];

    /** @param array{usage_records_days: int} $retentionConfig */
    public function __construct(
        private readonly WalletService $wallets,
        private readonly NotificationService $notifications,
        private readonly RegistrationService $registration,
        private readonly IdempotencyService $idempotency,
        private readonly Connection $db,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly array $retentionConfig,
    ) {
    }

    /** @return array<string, int> */
    public function run(string $job): array
    {
        $result = match ($job) {
            'release-orphans' => ['released' => $this->wallets->releaseOrphans()],
            'expire-lots' => $this->expireLots(),
            'expiry-reminders' => ['sent' => $this->notifications->sendExpiryReminders()],
            'purge' => $this->purge(),
            default => throw new \InvalidArgumentException(\sprintf('Unknown job "%s". Available: %s', $job, implode(', ', self::JOBS))),
        };
        $this->logger->info('Job {job} finished.', ['job' => $job] + $result);

        return $result;
    }

    /** @return array<string, int> */
    private function expireLots(): array
    {
        $lots = 0;
        $amount = 0;
        do {
            $ids = $this->wallets->findExpiredLotIds();
            foreach ($ids as $id) {
                $amount += $this->wallets->expireLot($id);
                ++$lots;
            }
        } while (\count($ids) >= 500);

        return ['lots' => $lots, 'amount' => $amount];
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
        ];
    }
}
