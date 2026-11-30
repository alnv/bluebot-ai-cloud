<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\CheckWalletThreshold;
use App\Message\DeliverCustomerWebhook;
use App\Message\ExpireCreditLots;
use App\Message\ProcessPaddleEvent;
use App\Message\PurgeStaleData;
use App\Message\ReleaseOrphanReservations;
use App\Message\SendExpiryReminders;
use App\Service\Billing\PaddleEventProcessor;
use App\Service\Maintenance\JobRunner;
use App\Service\Notification\CustomerWebhookSender;
use App\Service\Notification\NotificationService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class AppMessageHandlers
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PaddleEventProcessor $paddle,
        private readonly CustomerWebhookSender $webhooks,
        private readonly JobRunner $jobs,
    ) {
    }

    #[AsMessageHandler]
    public function checkThreshold(CheckWalletThreshold $m): void
    {
        $this->notifications->checkWallet($m->walletId);
    }

    #[AsMessageHandler]
    public function paddleEvent(ProcessPaddleEvent $m): void
    {
        $this->paddle->process($m->eventId);
    }

    #[AsMessageHandler]
    public function customerWebhook(DeliverCustomerWebhook $m): void
    {
        $this->webhooks->deliver($m->customerId, $m->event, $m->payload, $m->deliveryId);
    }

    #[AsMessageHandler]
    public function releaseOrphans(ReleaseOrphanReservations $m): void
    {
        $this->jobs->run('release-orphans');
    }

    #[AsMessageHandler]
    public function expireLots(ExpireCreditLots $m): void
    {
        $this->jobs->run('expire-lots');
    }

    #[AsMessageHandler]
    public function expiryReminders(SendExpiryReminders $m): void
    {
        $this->jobs->run('expiry-reminders');
    }

    #[AsMessageHandler]
    public function purge(PurgeStaleData $m): void
    {
        $this->jobs->run('purge');
    }
}
