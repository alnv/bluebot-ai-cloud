<?php

declare(strict_types=1);

namespace App\Service\Notification;

use App\Entity\Customer;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Delivers signed customer webhooks. Signature header: "X-Bluebot-Signature: t=<unix>,v1=<hex hmac-sha256(secret, t.body)>".
 * Private/internal networks are blocked (SSRF protection). Failures throw → Messenger retries with backoff.
 */
final class CustomerWebhookSender
{
    private HttpClientInterface $client;

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly EntityManagerInterface $em,
        private readonly SecretBox $secretBox,
        private readonly ClockInterface $clock,
    ) {
        $this->client = new NoPrivateNetworkHttpClient($httpClient);
    }

    /** @param array<string, mixed> $payload */
    public function deliver(string $customerId, string $event, array $payload, string $deliveryId): void
    {
        $customer = $this->em->find(Customer::class, $customerId);
        if (null === $customer || null === $customer->webhookUrl || null === $customer->webhookSecretEncrypted || Customer::STATUS_DELETED === $customer->status) {
            return;
        }
        $ts = $this->clock->now()->getTimestamp();
        $body = (string) json_encode([
            'id' => $deliveryId,
            'type' => $event,
            'created_at' => $this->clock->now()->format(\DATE_ATOM),
            'customer_id' => $customerId,
            'data' => $payload,
        ], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

        $response = $this->client->request('POST', $customer->webhookUrl, [
            'body' => $body,
            'timeout' => 10,
            'max_redirects' => 0,
            'headers' => [
                'Content-Type' => 'application/json',
                'User-Agent' => 'bluebot-webhooks/1.0',
                'X-Bluebot-Event' => $event,
                'X-Bluebot-Delivery' => $deliveryId,
                'X-Bluebot-Signature' => self::signature($body, $this->secretBox->decrypt($customer->webhookSecretEncrypted), $ts),
            ],
        ]);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException(\sprintf('Customer webhook returned HTTP %d.', $status));
        }
    }

    public static function signature(string $body, string $secret, int $ts): string
    {
        return \sprintf('t=%d,v1=%s', $ts, hash_hmac('sha256', $ts.'.'.$body, $secret));
    }
}
