<?php

declare(strict_types=1);

namespace App\Infrastructure\Paddle;

/**
 * Subset of the Paddle Billing API used by this service. https://developer.paddle.com/api-reference/overview.
 */
interface PaddleClientInterface
{
    /** @param array<string, mixed> $customData */
    public function createCustomer(string $email, ?string $name, array $customData = []): string;

    public function updateCustomer(string $customerId, ?string $name): void;

    public function createBusiness(string $customerId, string $name, ?string $taxIdentifier): string;

    public function updateBusiness(string $customerId, string $businessId, string $name, ?string $taxIdentifier): void;

    /**
     * Creates an automatically-collected transaction for one price and returns its id and checkout URL.
     *
     * @param array<string, string> $customData
     *
     * @return array{id: string, status: string, checkout_url: ?string}
     */
    public function createTransaction(string $priceId, string $customerId, ?string $businessId, array $customData, ?string $checkoutUrl): array;

    /** Returns a temporary (1 h) URL of the invoice PDF of a completed transaction. */
    public function getInvoiceUrl(string $transactionId): string;
}
