<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Domain\Money\MicroCredits;
use App\Domain\Wallet\ThresholdPolicy;
use App\Entity\Customer;
use App\Message\DeliverCustomerWebhook;
use App\Service\Mail\AppMailer;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * 80 % / zero balance notifications and expiry reminders. Every trigger is claimed with a conditional UPDATE,
 * so parallel workers send each notification exactly once.
 */
final class NotificationService
{
    private const DT = 'Y-m-d H:i:s';

    /** @param array{expiry_reminder_days: list<int>} $creditsConfig */
    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly ThresholdPolicy $policy,
        private readonly AppMailer $mailer,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
        private readonly array $creditsConfig,
    ) {
    }

    /** @return list<string> notifications sent (threshold, zero) */
    public function checkWallet(string $walletId): array
    {
        $w = $this->db->fetchAssociative('SELECT w.*, c.notification_threshold_percent, c.notify_on_zero, c.status AS customer_status FROM wallet w JOIN customer c ON c.id = w.customer_id WHERE w.id = :id', ['id' => $walletId]);
        if (false === $w || Customer::STATUS_DELETED === $w['customer_status']) {
            return [];
        }
        $balance = (int) $w['balance'];
        $afterTopup = (int) $w['balance_after_last_topup'];
        $percent = (int) $w['notification_threshold_percent'];
        $sent = [];
        $customer = null;

        if ($this->policy->shouldNotifyThreshold($balance, $afterTopup, $percent, null !== $w['threshold_notified_at']) && $this->claim($walletId, 'threshold_notified_at')) {
            $customer = $this->em->find(Customer::class, $w['customer_id']);
            \assert(null !== $customer);
            $this->mailer->sendThreshold($customer, (string) $w['type'], $balance, $percent);
            $this->webhook($customer, 'wallet.threshold_reached', ['wallet' => $w['type'], 'threshold_percent' => $percent, 'balance' => MicroCredits::toDecimal($balance), 'balance_after_last_topup' => MicroCredits::toDecimal($afterTopup)]);
            $this->log($customer->id, 'threshold', $walletId);
            $sent[] = 'threshold';
        }
        if ($this->policy->shouldNotifyZero($balance, (bool) $w['notify_on_zero'], null !== $w['zero_notified_at'], $afterTopup > 0) && $this->claim($walletId, 'zero_notified_at')) {
            $customer ??= $this->em->find(Customer::class, $w['customer_id']);
            \assert(null !== $customer);
            $this->mailer->sendZero($customer, (string) $w['type']);
            $this->webhook($customer, 'wallet.depleted', ['wallet' => $w['type'], 'balance' => MicroCredits::toDecimal($balance)]);
            $this->log($customer->id, 'zero', $walletId);
            $sent[] = 'zero';
        }

        return $sent;
    }

    /** Sends 30/7-day reminders for lots with remaining credit. Returns the number of reminders sent. */
    public function sendExpiryReminders(): int
    {
        $days = $this->creditsConfig['expiry_reminder_days'];
        if ([] === $days) {
            return 0;
        }
        rsort($days);
        $now = $this->clock->now();
        $lots = $this->db->fetchAllAssociative(
            'SELECT l.id FROM credit_lot l WHERE l.expired_at IS NULL AND l.remaining_amount > 0 AND l.expires_at > :now AND l.expires_at <= :horizon',
            ['now' => $now->format(self::DT), 'horizon' => $now->modify(\sprintf('+%d days', $days[0]))->format(self::DT)],
        );
        $count = 0;
        foreach ($lots as $lot) {
            $reminder = $this->db->transactional(function (Connection $db) use ($lot, $days, $now): ?array {
                $l = $db->fetchAssociative('SELECT l.*, w.type AS wallet_type, w.customer_id FROM credit_lot l JOIN wallet w ON w.id = l.wallet_id WHERE l.id = :id FOR UPDATE', ['id' => $lot['id']]);
                if (false === $l || (int) $l['remaining_amount'] <= 0) {
                    return null;
                }
                $expires = new \DateTimeImmutable((string) $l['expires_at']);
                /** @var list<int> $sent */
                $sent = json_decode((string) $l['reminders_sent'], true) ?: [];
                $applicable = array_values(array_filter($days, static fn (int $d): bool => $expires <= $now->modify(\sprintf('+%d days', $d))));
                $unsent = array_diff($applicable, $sent);
                if ([] === $unsent) {
                    return null;
                }
                $db->executeStatement('UPDATE credit_lot SET reminders_sent = :r WHERE id = :id', ['r' => json_encode(array_values(array_unique(array_merge($sent, $applicable)))), 'id' => $l['id']]);

                return ['lot' => $l, 'days' => min($unsent), 'expires' => $expires];
            });
            if (null === $reminder) {
                continue;
            }
            $customer = $this->em->find(Customer::class, $reminder['lot']['customer_id']);
            if (null === $customer || Customer::STATUS_DELETED === $customer->status) {
                continue;
            }
            $amount = (int) $reminder['lot']['remaining_amount'];
            $this->mailer->sendExpiryReminder($customer, (string) $reminder['lot']['wallet_type'], $amount, $reminder['expires'], (int) $reminder['days']);
            $this->webhook($customer, 'credit.expiring', [
                'wallet' => $reminder['lot']['wallet_type'],
                'lot_id' => $reminder['lot']['id'],
                'remaining' => MicroCredits::toDecimal($amount),
                'expires_at' => $reminder['expires']->format(\DATE_ATOM),
                'days_before' => $reminder['days'],
            ]);
            $this->log($customer->id, 'expiry_'.$reminder['days'], (string) $reminder['lot']['id']);
            ++$count;
        }

        return $count;
    }

    public function sendTest(Customer $customer): void
    {
        $this->mailer->sendTest($customer);
        $this->webhook($customer, 'notification.test', ['message' => 'This is a test notification.']);
        $this->log($customer->id, 'test', null);
    }

    /** @param array<string, mixed> $payload */
    private function webhook(Customer $customer, string $event, array $payload): void
    {
        if (null === $customer->webhookUrl || null === $customer->webhookSecretEncrypted) {
            return;
        }
        $this->bus->dispatch(new DeliverCustomerWebhook($customer->id, $event, $payload, 'evt_'.Uuid::v7()->toBase58()));
    }

    private function claim(string $walletId, string $column): bool
    {
        return 1 === $this->db->executeStatement(
            \sprintf('UPDATE wallet SET %1$s = :now WHERE id = :id AND %1$s IS NULL', $column),
            ['now' => $this->clock->now()->format(self::DT), 'id' => $walletId],
        );
    }

    private function log(string $customerId, string $kind, ?string $subject): void
    {
        $this->db->insert('notification_log', [
            'id' => Uuid::v7()->toRfc4122(),
            'customer_id' => $customerId,
            'kind' => $kind,
            'subject_id' => $subject,
            'channel' => 'email',
            'status' => 'queued',
            'created_at' => $this->clock->now()->format(self::DT),
        ]);
    }
}
