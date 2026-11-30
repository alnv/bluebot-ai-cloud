<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Static response queues for the mocked OVH and Paddle HTTP clients (survive kernel reboots between test requests).
 */
final class MockHttp
{
    /** @var array<string, list<MockResponse|\Closure>> */
    private static array $queues = ['ovh' => [], 'paddle' => []];

    /** @var array<string, list<array{method: string, url: string, body: array<string, mixed>, headers: array<mixed>}>> */
    public static array $requests = ['ovh' => [], 'paddle' => []];

    public static function reset(): void
    {
        self::$queues = ['ovh' => [], 'paddle' => []];
        self::$requests = ['ovh' => [], 'paddle' => []];
    }

    public static function queue(string $client, MockResponse|\Closure ...$responses): void
    {
        foreach ($responses as $response) {
            self::$queues[$client][] = $response;
        }
    }

    /** @param array<string, mixed> $options */
    public static function ovh(string $method, string $url, array $options): ResponseInterface
    {
        return self::next('ovh', $method, $url, $options);
    }

    /** @param array<string, mixed> $options */
    public static function paddle(string $method, string $url, array $options): ResponseInterface
    {
        return self::next('paddle', $method, $url, $options);
    }

    /** @param array<string, mixed> $options */
    private static function next(string $client, string $method, string $url, array $options): ResponseInterface
    {
        $decoded = isset($options['body']) && \is_string($options['body']) ? json_decode($options['body'], true) : null;
        /** @var array<string, mixed> $body */
        $body = \is_array($decoded) ? $decoded : [];
        self::$requests[$client][] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $options['headers'] ?? []];
        $next = array_shift(self::$queues[$client]);
        if (null === $next) {
            throw new \LogicException(\sprintf('No mocked %s response queued for %s %s.', $client, $method, $url));
        }

        return $next instanceof \Closure ? $next($method, $url, $options) : $next;
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json'] + $headers]);
    }
}
