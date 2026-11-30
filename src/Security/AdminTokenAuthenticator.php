<?php

declare(strict_types=1);

namespace App\Security;

use App\Http\ErrorResponder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class AdminTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        #[Autowire('%app.admin_token%')] private readonly string $adminToken,
        private readonly ErrorResponder $errors,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');
        $given = preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? $m[1] : '';
        // An empty configured token disables the admin API entirely.
        if (\strlen($this->adminToken) < 16 || '' === $given || !hash_equals($this->adminToken, $given)) {
            throw new CustomUserMessageAuthenticationException('invalid_admin_token');
        }

        return new SelfValidatingPassport(new UserBadge('admin', static fn (): AdminUser => new AdminUser()));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->errors->problem(401, 'invalid_admin_token', 'Invalid or missing admin token.');
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->errors->problem(401, 'invalid_admin_token', 'Invalid or missing admin token.');
    }
}
