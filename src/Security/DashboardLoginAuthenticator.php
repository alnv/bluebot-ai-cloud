<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\CustomCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;

/**
 * Single admin login for the dashboard. The password comes from ADMIN_DASHBOARD_PASSWORD;
 * an empty or too short value disables the login. Throttling: security.yaml (login_throttling).
 */
final class DashboardLoginAuthenticator extends AbstractLoginFormAuthenticator
{
    public const MIN_PASSWORD_LENGTH = 12;
    public const USERNAME = 'admin';

    private readonly string $password;

    public function __construct(
        #[Autowire('%app.dashboard_password%')] string $password,
        private readonly UrlGeneratorInterface $urls,
    ) {
        // Tolerate stray whitespace / Windows line endings from the env file.
        $this->password = trim($password);
    }

    public function authenticate(Request $request): Passport
    {
        if (\strlen($this->password) < self::MIN_PASSWORD_LENGTH) {
            throw new CustomUserMessageAuthenticationException('Der Dashboard-Login ist deaktiviert (ADMIN_DASHBOARD_PASSWORD fehlt oder ist zu kurz).');
        }

        // Returning a passport even for a wrong password lets login_throttling count the attempt.
        return new Passport(
            new UserBadge(self::USERNAME),
            new CustomCredentials(fn (string $given): bool => hash_equals($this->password, $given), (string) $request->request->get('password', '')),
            [new CsrfTokenBadge('dashboard_login', (string) $request->request->get('_csrf_token', ''))],
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        return new RedirectResponse($this->urls->generate('dashboard'));
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urls->generate('dashboard_login');
    }
}
