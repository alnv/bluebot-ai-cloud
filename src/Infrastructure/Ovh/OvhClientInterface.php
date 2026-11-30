<?php

declare(strict_types=1);

namespace App\Infrastructure\Ovh;

use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

interface OvhClientInterface
{
    /**
     * Sends a request to the OpenAI-compatible OVH endpoint. Returns once the response headers have arrived.
     * Connection errors before any byte was received are retried; nothing else is.
     *
     * @param array<string, mixed> $payload
     *
     * @throws UpstreamUnavailableException on connect/timeout errors
     */
    public function post(string $path, array $payload, bool $stream = false): ResponseInterface;

    public function stream(ResponseInterface $response): ResponseStreamInterface;
}
