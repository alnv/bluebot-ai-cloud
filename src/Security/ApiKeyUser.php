<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

final class ApiKeyUser implements UserInterface
{
    /** @param list<string> $scopes */
    public function __construct(
        public readonly string $customerId,
        public readonly string $apiKeyId,
        public readonly array $scopes,
        public readonly ?int $notificationThresholdPercent = null,
        public readonly ?bool $notifyOnZero = null,
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return \in_array($scope, $this->scopes, true);
    }

    public function getRoles(): array
    {
        return ['ROLE_CUSTOMER'];
    }

    // nothing to erase: the user holds no secrets (Symfony 7.3+ expects the marker)
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        \assert('' !== $this->apiKeyId);

        return $this->apiKeyId;
    }
}
