<?php

declare(strict_types=1);

namespace App\Infrastructure\Paddle;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HttpPaddleClient implements PaddleClientInterface
{
    /** @param array{api_key: string} $paddleConfig */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly array $paddleConfig,
    ) {
    }

    public function createCustomer(string $email, ?string $name, array $customData = []): string
    {
        try {
            $data = $this->request('POST', 'customers', array_filter([
                'email' => $email,
                'name' => $name,
                'custom_data' => [] !== $customData ? $customData : null,
            ], static fn ($v) => null !== $v));
        } catch (PaddleApiException $e) {
            // Email already exists in Paddle → reuse that customer.
            if ('customer_already_exists' === $e->paddleCode()) {
                if (preg_match('/ctm_[a-z\d]{26}/', (string) ($e->error['detail'] ?? ''), $m)) {
                    return $m[0];
                }
                $list = $this->request('GET', 'customers?'.http_build_query(['email' => $email]));
                if (isset($list[0]['id'])) {
                    return (string) $list[0]['id'];
                }
            }
            throw $e;
        }

        return (string) $data['id'];
    }

    public function updateCustomer(string $customerId, ?string $name): void
    {
        $this->request('PATCH', 'customers/'.rawurlencode($customerId), ['name' => $name]);
    }

    public function createBusiness(string $customerId, string $name, ?string $taxIdentifier): string
    {
        $data = $this->request('POST', 'customers/'.rawurlencode($customerId).'/businesses', array_filter([
            'name' => $name,
            'tax_identifier' => $taxIdentifier,
        ], static fn ($v) => null !== $v && '' !== $v));

        return (string) $data['id'];
    }

    public function updateBusiness(string $customerId, string $businessId, string $name, ?string $taxIdentifier): void
    {
        $this->request('PATCH', 'customers/'.rawurlencode($customerId).'/businesses/'.rawurlencode($businessId), [
            'name' => $name,
            'tax_identifier' => $taxIdentifier,
        ]);
    }

    public function createTransaction(string $priceId, string $customerId, ?string $businessId, array $customData, ?string $checkoutUrl): array
    {
        $body = [
            'items' => [['price_id' => $priceId, 'quantity' => 1]],
            // Credits are booked in EUR: without a fixed currency Paddle localises the checkout (e.g. USD),
            // which the webhook then has to reject.
            'currency_code' => 'EUR',
            'customer_id' => $customerId,
            'collection_mode' => 'automatic',
            'custom_data' => $customData,
        ];
        if (null !== $businessId) {
            $body['business_id'] = $businessId;
        }
        if (null !== $checkoutUrl && '' !== $checkoutUrl) {
            $body['checkout'] = ['url' => $checkoutUrl];
        }
        $data = $this->request('POST', 'transactions', $body);

        return [
            'id' => (string) $data['id'],
            'status' => (string) ($data['status'] ?? ''),
            'checkout_url' => isset($data['checkout']['url']) ? (string) $data['checkout']['url'] : null,
        ];
    }

    public function getInvoiceUrl(string $transactionId): string
    {
        $data = $this->request('GET', 'transactions/'.rawurlencode($transactionId).'/invoice');

        return (string) ($data['url'] ?? '');
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        if ('' === $this->paddleConfig['api_key']) {
            throw new PaddleApiException('Paddle API key is not configured.');
        }
        $options = ['headers' => ['Authorization' => 'Bearer '.$this->paddleConfig['api_key']]];
        if (null !== $body) {
            $options['json'] = $body;
        }
        try {
            $response = $this->httpClient->request($method, $path, $options);
            $status = $response->getStatusCode();
            $json = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new PaddleApiException('Paddle API request failed: '.$e->getMessage(), 0, [], $e);
        }
        if ($status >= 300) {
            $error = \is_array($json['error'] ?? null) ? $json['error'] : [];
            throw new PaddleApiException(\sprintf('Paddle API error %d: %s', $status, (string) ($error['detail'] ?? $error['code'] ?? 'unknown')), $status, $error);
        }

        return \is_array($json['data'] ?? null) ? $json['data'] : [];
    }
}
