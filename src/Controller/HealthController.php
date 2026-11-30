<?php

declare(strict_types=1);

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class HealthController
{
    /** @param array{access_token: string} $ovhConfig */
    public function __construct(
        private readonly Connection $db,
        #[Autowire(service: 'cache.rate_limiter')] private readonly CacheInterface $cache,
        #[Autowire(service: 'ovh.client')] private readonly HttpClientInterface $ovh,
        private readonly array $ovhConfig,
    ) {
    }

    #[Route('/health', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $checks = [];
        $checks['database'] = $this->check(fn () => $this->db->fetchOne('SELECT 1'));
        $checks['cache'] = $this->check(fn () => $this->cache->get('health_probe', static fn () => 'ok'));
        if ('1' === $request->query->get('upstream')) {
            $checks['upstream'] = $this->check(function (): void {
                $status = $this->ovh->request('GET', 'models', ['headers' => ['Authorization' => 'Bearer '.$this->ovhConfig['access_token']], 'timeout' => 5])->getStatusCode();
                if ($status >= 400) {
                    throw new \RuntimeException('HTTP '.$status);
                }
            });
        }
        $healthy = !\in_array('fail', $checks, true);

        return new JsonResponse(['status' => $healthy ? 'ok' : 'degraded', 'checks' => $checks], $healthy ? 200 : 503);
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (\Throwable) {
            return 'fail';
        }
    }
}
