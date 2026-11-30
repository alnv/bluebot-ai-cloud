<?php

declare(strict_types=1);

namespace App\Infrastructure\Ovh;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class HttpOvhClient implements OvhClientInterface
{
    /**
     * @param array{base_url: string, access_token: string, read_timeout: int, connect_retries: int} $ovhConfig
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $inferenceLogger,
        private readonly array $ovhConfig,
    ) {
    }

    public function post(string $path, array $payload, bool $stream = false): ResponseInterface
    {
        $attempts = 1 + max(0, $this->ovhConfig['connect_retries']);
        $last = null;
        for ($i = 1; $i <= $attempts; ++$i) {
            try {
                $headers = ['Accept' => $stream ? 'text/event-stream' : 'application/json'];
                // Without a token OVH serves anonymous requests with a very low rate limit (local development only).
                if ('' !== $this->ovhConfig['access_token']) {
                    $headers['Authorization'] = 'Bearer '.$this->ovhConfig['access_token'];
                }
                $response = $this->httpClient->request('POST', ltrim($path, '/'), [
                    'json' => $payload,
                    'headers' => $headers,
                    // Inactivity timeout: applies to connecting and to every gap between received bytes.
                    'timeout' => $this->ovhConfig['read_timeout'],
                ]);
                $response->getStatusCode(); // wait for headers – transport errors surface here

                return $response;
            } catch (TimeoutExceptionInterface $e) {
                // A timeout may mean the request was processed – never retry.
                throw new UpstreamUnavailableException('Upstream timeout.', true, $e);
            } catch (TransportExceptionInterface $e) {
                $last = $e;
                $this->inferenceLogger->warning('Upstream connection failed (attempt {attempt}/{max}): {message}', ['attempt' => $i, 'max' => $attempts, 'message' => $e->getMessage()]);
                if ($i < $attempts) {
                    usleep(random_int(100_000, 300_000) * $i);
                }
            }
        }

        throw new UpstreamUnavailableException('Upstream unavailable.', false, $last);
    }

    public function stream(ResponseInterface $response): ResponseStreamInterface
    {
        return $this->httpClient->stream($response, (float) $this->ovhConfig['read_timeout']);
    }
}
