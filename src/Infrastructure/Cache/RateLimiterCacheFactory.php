<?php

declare(strict_types=1);

namespace App\Infrastructure\Cache;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * Storage for the rate limiters: Redis when REDIS_URL is set (no DB writes per request, works on every node),
 * otherwise the configured fallback pool (database, filesystem in tests).
 */
final class RateLimiterCacheFactory
{
    public static function create(?string $redisUrl, CacheItemPoolInterface $fallback): CacheItemPoolInterface
    {
        if (null === $redisUrl || '' === trim($redisUrl)) {
            return $fallback;
        }

        return new RedisAdapter(RedisAdapter::createConnection($redisUrl), 'rate_limiter');
    }
}
