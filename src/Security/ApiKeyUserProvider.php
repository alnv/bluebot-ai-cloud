<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Stateless firewalls never refresh users; users are created by the authenticators' UserBadge loaders.
 *
 * @implements UserProviderInterface<UserInterface>
 */
final class ApiKeyUserProvider implements UserProviderInterface
{
    public function refreshUser(UserInterface $user): UserInterface
    {
        throw new UnsupportedUserException('Stateless authentication only.');
    }

    public function supportsClass(string $class): bool
    {
        return ApiKeyUser::class === $class || AdminUser::class === $class;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        throw new UserNotFoundException();
    }
}
