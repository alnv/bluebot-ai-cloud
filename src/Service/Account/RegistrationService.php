<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\ApiKey;
use App\Entity\Customer;
use App\Entity\VerificationToken;
use App\Http\ApiException;
use App\Http\JsonInput;
use App\Security\ApiKeyGenerator;
use App\Service\Mail\AppMailer;
use App\Service\RateLimit\RateLimitService;
use App\Service\Wallet\WalletService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Self-registration with double opt-in.
 *
 * Registering an address that already belongs to an active account answers 409 "account_exists", so clients
 * can offer account recovery right away (POST /api/v1/recover). Resend and recover still never reveal whether
 * an address is registered; registration attempts stay rate limited per IP and per e-mail domain.
 */
final class RegistrationService
{
    private const INVALID_TOKEN = 'The token is invalid or has expired.';

    /** @var array<string, true>|null */
    private ?array $blockedDomains = null;

    /**
     * @param array{enabled: bool, verification_ttl_hours: int, recover_ttl_hours: int, delete_unverified_after_days: int, blocked_email_domains_file: string} $registrationConfig
     * @param array{terms_version: string, privacy_version: string}                                                                                            $legalConfig
     * @param array{default_threshold_percent: int, notify_on_zero: bool}                                                                                      $notificationConfig
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly WalletService $wallets,
        private readonly ApiKeyService $keys,
        private readonly AppMailer $mailer,
        private readonly RateLimitService $rateLimits,
        private readonly CustomerProfile $profile,
        private readonly ClockInterface $clock,
        private readonly array $registrationConfig,
        private readonly array $legalConfig,
        private readonly array $notificationConfig,
    ) {
    }

    public function register(JsonInput $in, string $ip): void
    {
        if (!$this->registrationConfig['enabled']) {
            throw new ApiException(403, 'registration_disabled', 'Self-registration is currently disabled.');
        }

        $email = $in->email('email');
        $data = $this->profile->readProfile($in, true);
        if (true !== $in->bool('accept_terms')) {
            $in->add('accept_terms', 'You must accept the terms of service.');
        }
        if (true !== $in->bool('accept_privacy')) {
            $in->add('accept_privacy', 'You must accept the privacy policy.');
        }
        if ($in->has('terms_version') && $in->string('terms_version', false, 20) !== $this->legalConfig['terms_version']) {
            $in->add('terms_version', \sprintf('The current terms version is "%s".', $this->legalConfig['terms_version']));
        }
        if ($in->has('privacy_version') && $in->string('privacy_version', false, 20) !== $this->legalConfig['privacy_version']) {
            $in->add('privacy_version', \sprintf('The current privacy policy version is "%s".', $this->legalConfig['privacy_version']));
        }
        $in->assertValid();
        \assert(null !== $email);

        $limit = $this->rateLimits->consumeRegistrationIp($ip);
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests($limit->getRetryAfter()->getTimestamp() - time(), 'Too many registration attempts. Please retry later.');
        }
        $domain = substr((string) strrchr($email, '@'), 1);
        $limit = $this->rateLimits->consumeRegistrationDomain($domain);
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests($limit->getRetryAfter()->getTimestamp() - time(), 'Too many registration attempts. Please retry later.');
        }
        if ($this->isBlockedDomain($domain)) {
            throw ApiException::validation(['email' => ['Disposable e-mail addresses are not allowed.']]);
        }

        $existing = $this->em->getRepository(Customer::class)->findOneBy(['email' => $email]);
        if (null === $existing) {
            $now = $this->clock->now();
            $customer = new Customer($email, (string) $data['customer_type'], (string) $data['name'], $this->legalConfig['terms_version'], $this->legalConfig['privacy_version'], $now);
            $this->profile->apply($customer, $data);
            $customer->notificationThresholdPercent = $this->notificationConfig['default_threshold_percent'];
            $customer->notifyOnZero = $this->notificationConfig['notify_on_zero'];
            $this->em->persist($customer);
            $this->issueVerification($customer);

            return;
        }
        if (Customer::STATUS_PENDING === $existing->status) {
            $this->issueVerification($existing);

            return;
        }
        if (Customer::STATUS_ACTIVE === $existing->status) {
            throw ApiException::conflict('An account with this e-mail address already exists. Use account recovery (POST /api/v1/recover) to get a new API key.', 'account_exists');
        }
        if (Customer::STATUS_SUSPENDED === $existing->status) {
            throw ApiException::forbidden('This account is suspended. Please contact support.', 'account_suspended');
        }
    }

    /** @return array{customer: Customer, key: ApiKey, plain: string} */
    public function verify(string $token): array
    {
        $vt = $this->consumeToken($token, VerificationToken::PURPOSE_REGISTER);
        $customer = $vt->customer;
        if (Customer::STATUS_PENDING !== $customer->status) {
            throw ApiException::badRequest(self::INVALID_TOKEN, 'invalid_token');
        }
        $customer->status = Customer::STATUS_ACTIVE;
        $customer->verifiedAt = $this->clock->now();
        [$key, $plain] = $this->keys->create($customer, 'Default', null, null, false);
        $this->em->flush();
        $this->wallets->createWallets($customer->id);

        return ['customer' => $customer, 'key' => $key, 'plain' => $plain];
    }

    public function resend(string $email): void
    {
        $limit = $this->rateLimits->consumeEmailAction('resend', $email);
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests($limit->getRetryAfter()->getTimestamp() - time());
        }
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['email' => mb_strtolower($email)]);
        if (null !== $customer && Customer::STATUS_PENDING === $customer->status) {
            $this->issueVerification($customer);
        }
    }

    public function recover(string $email): void
    {
        $limit = $this->rateLimits->consumeEmailAction('recover', $email);
        if (!$limit->isAccepted()) {
            throw ApiException::tooManyRequests($limit->getRetryAfter()->getTimestamp() - time());
        }
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['email' => mb_strtolower($email)]);
        if (null === $customer || Customer::STATUS_ACTIVE !== $customer->status) {
            return;
        }
        $plain = ApiKeyGenerator::token();
        $now = $this->clock->now();
        $ttl = $this->registrationConfig['recover_ttl_hours'];
        $this->em->persist(new VerificationToken($customer, VerificationToken::PURPOSE_RECOVER, hash('sha256', $plain), $now->modify(\sprintf('+%d hours', $ttl)), $now));
        $this->em->flush();
        $this->mailer->sendRecover($customer->email, $customer->name, $plain, $ttl);
    }

    /** @return array{key: ApiKey, plain: string} */
    public function confirmRecover(string $token, ?string $keyName): array
    {
        $vt = $this->consumeToken($token, VerificationToken::PURPOSE_RECOVER);
        if (Customer::STATUS_ACTIVE !== $vt->customer->status) {
            throw ApiException::badRequest(self::INVALID_TOKEN, 'invalid_token');
        }
        [$key, $plain] = $this->keys->create($vt->customer, $keyName ?? 'Recovered key', null, null, false);
        $this->em->flush();

        return ['key' => $key, 'plain' => $plain];
    }

    /** Deletes unverified accounts older than the configured number of days. */
    public function deleteUnverified(): int
    {
        $cutoff = $this->clock->now()->modify(\sprintf('-%d days', $this->registrationConfig['delete_unverified_after_days']));

        return (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM customer WHERE status = :s AND created_at < :cutoff AND NOT EXISTS (SELECT 1 FROM topup t WHERE t.customer_id = customer.id)',
            ['s' => Customer::STATUS_PENDING, 'cutoff' => $cutoff->format('Y-m-d H:i:s')],
        );
    }

    public function isBlockedDomain(string $domain): bool
    {
        if (null === $this->blockedDomains) {
            $this->blockedDomains = [];
            $file = $this->registrationConfig['blocked_email_domains_file'];
            if (is_file($file)) {
                foreach (file($file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    $line = mb_strtolower(trim($line));
                    if ('' !== $line && !str_starts_with($line, '#')) {
                        $this->blockedDomains[$line] = true;
                    }
                }
            }
        }
        $domain = mb_strtolower($domain);
        // also matches subdomains: foo.mailinator.com → mailinator.com
        $parts = explode('.', $domain);
        while (\count($parts) >= 2) {
            if (isset($this->blockedDomains[implode('.', $parts)])) {
                return true;
            }
            array_shift($parts);
        }

        return false;
    }

    private function issueVerification(Customer $customer): void
    {
        $plain = ApiKeyGenerator::token();
        $now = $this->clock->now();
        $ttl = $this->registrationConfig['verification_ttl_hours'];
        $this->em->wrapInTransaction(function () use ($customer, $plain, $now, $ttl): void {
            $this->em->persist(new VerificationToken($customer, VerificationToken::PURPOSE_REGISTER, hash('sha256', $plain), $now->modify(\sprintf('+%d hours', $ttl)), $now));
            // Write the registration before enqueueing, but only commit if enqueueing succeeds.
            $this->em->flush();
            $this->mailer->sendVerification($customer->email, $customer->name, $plain, $ttl);
        });
    }

    private function consumeToken(string $token, string $purpose): VerificationToken
    {
        $vt = $this->em->getRepository(VerificationToken::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
        $now = $this->clock->now();
        if (null === $vt || $vt->purpose !== $purpose || null !== $vt->usedAt || $vt->expiresAt <= $now) {
            throw ApiException::badRequest(self::INVALID_TOKEN, 'invalid_token');
        }
        // Atomic single use (parallel requests with the same token).
        $affected = $this->em->getConnection()->executeStatement(
            'UPDATE verification_token SET used_at = :now WHERE id = :id AND used_at IS NULL',
            ['now' => $now->format('Y-m-d H:i:s'), 'id' => $vt->id],
        );
        if (1 !== $affected) {
            throw ApiException::badRequest(self::INVALID_TOKEN, 'invalid_token');
        }
        $vt->usedAt = $now;

        return $vt;
    }
}
