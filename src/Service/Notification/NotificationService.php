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
 * 80 % / zero balance notifications. Every trigger is claimed with a conditional UPDATE,
 * so parallel workers send each notification exactly once.
 */
final class NotificationService
{
    private const DT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly ThresholdPolicy $policy,
        private readonly AppMailer $mailer,
        private readonly MessageBusInterface $bus,
        private readonly ClockInterface $clock,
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
