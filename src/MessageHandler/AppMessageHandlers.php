<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ArchiveLedger;
use App\Message\CheckWalletThreshold;
use App\Message\DeliverCustomerWebhook;
use App\Message\ProcessPaddleEvent;
use App\Message\PurgeLedgerArchive;
use App\Message\PurgeStaleData;
use App\Message\ReleaseOrphanReservations;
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
    public function purge(PurgeStaleData $m): void
    {
        $this->jobs->run('purge');
    }

    #[AsMessageHandler]
    public function archiveLedger(ArchiveLedger $m): void
    {
        $this->jobs->run('archive-ledger');
    }

    #[AsMessageHandler]
    public function purgeLedgerArchive(PurgeLedgerArchive $m): void
    {
        $this->jobs->run('purge-ledger-archive');
    }
}
