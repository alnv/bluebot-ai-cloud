<?php

declare(strict_types=1);

namespace App\Service\RateLimit;

use App\Domain\Pricing\ModelDefinition;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * Central place for all rate limiters. Limits come from configuration (app.rate_limits / app.models.*.global_rpm).
 */
final class RateLimitService
{
    /** @var array<string, RateLimiterFactory> */
    private array $factories = [];

    /**
     * @param array{api_key_per_minute: int, register_per_ip_per_hour: int, register_per_domain_per_hour: int, email_actions_per_hour: int} $rateLimitConfig
     */
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly LockFactory $lockFactory,
        private readonly array $rateLimitConfig,
    ) {
    }

    public function consumeApiKey(string $apiKeyId): RateLimit
    {
        return $this->factory('api_key', 'token_bucket', $this->rateLimitConfig['api_key_per_minute'], '1 minute')->create($apiKeyId)->consume();
    }

    /** Shared OVH limit (requests/min per project and model) – applies to all customers together. */
    public function consumeUpstream(ModelDefinition $model): RateLimit
    {
        return $this->factory('upstream_'.$model->id, 'sliding_window', $model->globalRpm, '1 minute')->create('global')->consume();
    }

    public function consumeRegistrationIp(string $ip): RateLimit
    {
        return $this->factory('register_ip', 'fixed_window', $this->rateLimitConfig['register_per_ip_per_hour'], '1 hour')->create($ip)->consume();
    }

    public function consumeRegistrationDomain(string $domain): RateLimit
    {
        return $this->factory('register_domain', 'fixed_window', $this->rateLimitConfig['register_per_domain_per_hour'], '1 hour')->create($domain)->consume();
    }

    /** Resend / recover per e-mail address (hashed, no PII in the cache). */
    public function consumeEmailAction(string $action, string $email): RateLimit
    {
        return $this->factory('email_'.$action, 'fixed_window', $this->rateLimitConfig['email_actions_per_hour'], '1 hour')->create(hash('sha256', mb_strtolower(trim($email))))->consume();
    }

    private function factory(string $id, string $policy, int $limit, string $interval): RateLimiterFactory
    {
        $key = $id.'|'.$limit;

        return $this->factories[$key] ??= new RateLimiterFactory(
            'token_bucket' === $policy
                ? ['id' => $id, 'policy' => $policy, 'limit' => max(1, $limit), 'rate' => ['interval' => $interval, 'amount' => max(1, $limit)]]
                : ['id' => $id, 'policy' => $policy, 'limit' => max(1, $limit), 'interval' => $interval],
            $this->storage,
            $this->lockFactory,
        );
    }
}
