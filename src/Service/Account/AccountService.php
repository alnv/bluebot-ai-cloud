<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\Customer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class AccountService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * GDPR deletion: personal data is removed immediately; ledger, top-ups and usage metadata stay pseudonymized
     * (linked only to the customer id) for statutory retention periods. Remaining credit is forfeited (see terms).
     */
    public function delete(Customer $customer): void
    {
        $now = $this->clock->now();
        $conn = $this->em->getConnection();
        $conn->transactional(function () use ($customer, $now, $conn): void {
            $conn->executeStatement('UPDATE api_key SET revoked_at = :now WHERE customer_id = :c AND revoked_at IS NULL', ['now' => $now->format('Y-m-d H:i:s'), 'c' => $customer->id]);
            $conn->executeStatement('DELETE FROM verification_token WHERE customer_id = :c', ['c' => $customer->id]);
            $customer->status = Customer::STATUS_DELETED;
            $customer->email = \sprintf('deleted+%s@invalid.invalid', $customer->id);
            $customer->name = 'deleted';
            $customer->companyName = null;
            $customer->vatId = null;
            $customer->billingAddress = null;
            $customer->notificationEmail = null;
            $customer->webhookUrl = null;
            $customer->webhookSecretEncrypted = null;
            $customer->deletedAt = $now;
            $this->em->flush();
        });
        $this->logger->info('Customer account deleted (pseudonymized).', ['customer_id' => $customer->id]);
    }
}
