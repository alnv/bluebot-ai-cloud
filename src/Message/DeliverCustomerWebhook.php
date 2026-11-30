<?php

declare(strict_types=1);

namespace App\Message;

final class DeliverCustomerWebhook implements AsyncMessageInterface
{
    /** @param array<string, mixed> $payload */
    public function __construct(public string $customerId, public string $event, public array $payload, public string $deliveryId)
    {
    }
}
