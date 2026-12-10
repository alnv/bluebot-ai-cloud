<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

final class AdminUser implements UserInterface
{
    public function getRoles(): array
    {
        return ['ROLE_ADMIN'];
    }

    // nothing to erase: the user holds no secrets (Symfony 7.3+ expects the marker)
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return 'admin';
    }
}
