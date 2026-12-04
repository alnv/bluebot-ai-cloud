<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Customer;
use App\Http\ErrorResponder;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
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

final class ApiKeyAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const ATTR_SUSPENDED = 'account_suspended';

    public function __construct(
        private readonly Connection $db,
        private readonly ErrorResponder $errors,
        private readonly ClockInterface $clock,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return true;
    }

    public function authenticate(Request $request): Passport
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            throw new CustomUserMessageAuthenticationException('missing_api_key');
        }
        $hash = ApiKeyGenerator::hash($m[1]);

        return new SelfValidatingPassport(new UserBadge($hash, function (string $hash): ApiKeyUser {
            $row = $this->db->fetchAssociative(
                'SELECT k.id, k.customer_id, k.scopes, k.expires_at, k.revoked_at, k.last_used_at, c.status, c.notification_threshold_percent, c.notify_on_zero
                   FROM api_key k JOIN customer c ON c.id = k.customer_id
                  WHERE k.key_hash = :h',
                ['h' => $hash],
            );
            $now = $this->clock->now();
            if (false === $row || null !== $row['revoked_at'] || (null !== $row['expires_at'] && new \DateTimeImmutable((string) $row['expires_at']) <= $now)) {
                throw new CustomUserMessageAuthenticationException('invalid_api_key');
            }
            if (Customer::STATUS_SUSPENDED === $row['status']) {
                throw new CustomUserMessageAuthenticationException(self::ATTR_SUSPENDED);
            }
            if (Customer::STATUS_ACTIVE !== $row['status']) {
                throw new CustomUserMessageAuthenticationException('invalid_api_key');
            }
            // Throttled last-used timestamp (at most once per 5 minutes).
            if (null === $row['last_used_at'] || new \DateTimeImmutable((string) $row['last_used_at']) < $now->modify('-5 minutes')) {
                $this->db->executeStatement('UPDATE api_key SET last_used_at = :now WHERE id = :id', ['now' => $now->format('Y-m-d H:i:s'), 'id' => $row['id']]);
            }
            /** @var list<string> $scopes */
            $scopes = json_decode((string) $row['scopes'], true, 512, \JSON_THROW_ON_ERROR);

            return new ApiKeyUser((string) $row['customer_id'], (string) $row['id'], $scopes, (int) $row['notification_threshold_percent'], (bool) $row['notify_on_zero']);
        }));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return match ($exception->getMessageKey()) {
            'missing_api_key' => $this->errors->forRequest($request, 401, 'missing_api_key', 'You did not provide an API key. Send it as "Authorization: Bearer sk_live_...".'),
            self::ATTR_SUSPENDED => $this->errors->forRequest($request, 403, 'account_suspended', 'This account is suspended.'),
            default => $this->errors->forRequest($request, 401, 'invalid_api_key', 'Incorrect, expired or revoked API key provided.'),
        };
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->errors->forRequest($request, 401, 'missing_api_key', 'Authentication required.');
    }
}
