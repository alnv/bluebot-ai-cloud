<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Domain\Security\Scope;
use App\Entity\ApiKey;
use App\Entity\Customer;
use App\Security\ApiKeyGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final class ApiKeyService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApiKeyGenerator $generator,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string>|null $scopes null = all scopes
     *
     * @return array{0: ApiKey, 1: string} entity and plain-text key (shown exactly once)
     */
    public function create(Customer $customer, string $name, ?array $scopes = null, ?\DateTimeImmutable $expiresAt = null, bool $flush = true): array
    {
        $generated = $this->generator->generate();
        $key = new ApiKey($customer, $name, $generated['prefix'], $generated['hash'], $scopes ?? Scope::all(), $expiresAt, $this->clock->now());
        $this->em->persist($key);
        if ($flush) {
            $this->em->flush();
        }

        return [$key, $generated['plain']];
    }

    /** @return array<string, mixed> */
    public static function toArray(ApiKey $key, ?string $plain = null): array
    {
        $data = [
            'id' => $key->id,
            'object' => 'api_key',
            'name' => $key->name,
            'prefix' => ApiKeyGenerator::KEY_PREFIX.$key->prefix,
            'scopes' => $key->scopes,
            'created_at' => $key->createdAt->format(\DATE_ATOM),
            'expires_at' => $key->expiresAt?->format(\DATE_ATOM),
            'last_used_at' => $key->lastUsedAt?->format(\DATE_ATOM),
            'revoked_at' => $key->revokedAt?->format(\DATE_ATOM),
        ];
        if (null !== $plain) {
            $data['key'] = $plain;
            $data['notice'] = 'Store this key securely. It is shown only once.';
        }

        return $data;
    }
}
