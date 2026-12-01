<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Customer;
use App\Tests\Support\ApiTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Uid\Uuid;

final class RegistrationTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function payload(string $email, array $override = []): array
    {
        return $override + [
            'email' => $email,
            'customer_type' => 'consumer',
            'name' => 'Erika Mustermann',
            'accept_terms' => true,
            'accept_privacy' => true,
        ];
    }

    private function email(): string
    {
        return 'u'.Uuid::v4()->toBase58().'@example.org';
    }

    private function tokenFromLastMail(): string
    {
        $mails = $this->sentEmails();
        self::assertNotEmpty($mails);
        $last = array_pop($mails);
        self::assertNotNull($last);
        if (!preg_match('/"token": "([A-Za-z0-9_\-]+)"/', (string) $last->getTextBody(), $m)) {
            self::fail('No token in e-mail.');
        }

        return $m[1];
    }

    public function testRegisterVerifyReturnsFirstKeyExactlyOnce(): void
    {
        $email = $this->email();
        $res = $this->api('POST', '/api/v1/register', $this->payload($email));
        self::assertSame(202, $this->httpStatus());
        self::assertSame('accepted', $res['status']);
        $token = $this->tokenFromLastMail();

        // unverified account cannot use anything (no key exists yet) and cannot top up
        $res = $this->api('POST', '/api/v1/register/verify', ['token' => $token]);
        self::assertSame(201, $this->httpStatus());
        self::assertSame('active', $res['customer']['status']);
        self::assertMatchesRegularExpression('/^sk_live_[A-Za-z0-9]{40}$/', $res['api_key']['key']);
        $key = $res['api_key']['key'];

        $this->api('GET', '/api/v1/wallets', null, $key);
        self::assertSame(200, $this->httpStatus());

        $res = $this->api('POST', '/api/v1/register/verify', ['token' => $token]);
        self::assertSame(400, $this->httpStatus(), 'token is single-use');
        self::assertSame('invalid_token', $res['code']);

        $res = $this->api('GET', '/api/v1/keys', null, $key);
        self::assertArrayNotHasKey('key', $res['data'][0], 'plain key is never listed again');
    }

    public function testRegistrationDoesNotSaveCustomerWhenMailEnqueueFails(): void
    {
        $email = $this->email();
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willThrowException(new TransportException('Test mail enqueue failure.'));
        self::getContainer()->set(MailerInterface::class, $mailer);
        $connection = self::getContainer()->get('doctrine')->getConnection();

        $res = $this->api('POST', '/api/v1/register', $this->payload($email));

        self::assertSame(500, $this->httpStatus());
        self::assertSame('internal_error', $res['code']);
        self::assertFalse($connection->fetchOne('SELECT id FROM customer WHERE email = ?', [$email]));
    }

    public function testBusinessRegistrationRequiresCompanyAndValidVatId(): void
    {
        $res = $this->api('POST', '/api/v1/register', $this->payload($this->email(), ['customer_type' => 'business', 'vat_id' => 'not valid!']));
        self::assertSame(422, $this->httpStatus());
        self::assertArrayHasKey('company_name', $res['violations']);
        self::assertArrayHasKey('vat_id', $res['violations']);
        self::assertSame('application/problem+json', $this->header('Content-Type'));

        $this->api('POST', '/api/v1/register', $this->payload($this->email(), ['customer_type' => 'business', 'company_name' => 'ACME GmbH', 'vat_id' => 'DE 123.456.789', 'billing_address' => ['line1' => 'Hauptstr. 1', 'postal_code' => '10115', 'city' => 'Berlin', 'country_code' => 'de']]));
        self::assertSame(202, $this->httpStatus());
    }

    public function testExpiredTokenIsRejected(): void
    {
        self::mockTime('2026-11-25 10:00:00');
        $this->api('POST', '/api/v1/register', $this->payload($this->email()));
        $token = $this->tokenFromLastMail();
        self::mockTime('2026-11-26 10:00:01');
        $res = $this->api('POST', '/api/v1/register/verify', ['token' => $token]);
        self::assertSame(400, $this->httpStatus());
        self::assertSame('invalid_token', $res['code']);
    }

    public function testRegisteringAnActiveAccountAnswersConflict(): void
    {
        $email = $this->email();
        $this->api('POST', '/api/v1/register', $this->payload($email));
        $this->api('POST', '/api/v1/register/verify', ['token' => $this->tokenFromLastMail()]);
        self::assertSame(201, $this->httpStatus());

        // known active address: 409 so the client can offer recovery, no mail
        $res = $this->api('POST', '/api/v1/register', $this->payload($email));
        self::assertSame(409, $this->httpStatus());
        self::assertSame('account_exists', $res['code']);
        self::assertCount(0, $this->sentEmails());

        // recovery right away issues a new key
        $this->api('POST', '/api/v1/recover', ['email' => $email]);
        $key = $this->api('POST', '/api/v1/recover/confirm', ['token' => $this->tokenFromLastMail()]);
        self::assertSame(201, $this->httpStatus());
        self::assertNotEmpty($key['api_key']['key']);
    }

    public function testRecoverAndResendDoNotRevealRegisteredAddresses(): void
    {
        $email = $this->email();
        $this->api('POST', '/api/v1/register', $this->payload($email));
        $this->api('POST', '/api/v1/register/verify', ['token' => $this->tokenFromLastMail()]);
        self::assertSame(201, $this->httpStatus());

        $r1 = $this->api('POST', '/api/v1/recover', ['email' => $email]);
        self::assertCount(1, $this->sentEmails(), 'recover mail for a known address');
        $r2 = $this->api('POST', '/api/v1/recover', ['email' => $this->email()]);
        self::assertCount(0, $this->sentEmails(), 'nothing for an unknown address');
        self::assertSame($r1, $r2);
        $r3 = $this->api('POST', '/api/v1/register/resend', ['email' => $email]);
        self::assertSame(202, $this->httpStatus());
        self::assertSame($r1, $r3);
        self::assertCount(0, $this->sentEmails(), 'no new verification for an active account');
    }

    public function testRecoverCreatesAdditionalKeyAndKeepsOldOne(): void
    {
        $email = $this->email();
        $this->api('POST', '/api/v1/register', $this->payload($email));
        $old = $this->api('POST', '/api/v1/register/verify', ['token' => $this->tokenFromLastMail()])['api_key']['key'];

        $this->api('POST', '/api/v1/recover', ['email' => $email]);
        $res = $this->api('POST', '/api/v1/recover/confirm', ['token' => $this->tokenFromLastMail(), 'name' => 'Laptop']);
        self::assertSame(201, $this->httpStatus());
        $new = $res['api_key']['key'];
        self::assertNotSame($old, $new);
        $this->api('GET', '/api/v1/account', null, $old);
        self::assertSame(200, $this->httpStatus());
        $this->api('GET', '/api/v1/account', null, $new);
        self::assertSame(200, $this->httpStatus());
    }

    public function testRateLimitPerIp(): void
    {
        $ip = '2001:db8::'.bin2hex(random_bytes(2)).':'.bin2hex(random_bytes(2)); // unique per run (limiter storage persists)
        for ($i = 0; $i < 5; ++$i) {
            $this->api('POST', '/api/v1/register', $this->payload($this->email()), null, [], $ip);
            self::assertSame(202, $this->httpStatus());
        }
        $email = $this->email();
        $res = $this->api('POST', '/api/v1/register', $this->payload($email), null, [], $ip);
        self::assertSame(429, $this->httpStatus());
        self::assertSame('rate_limit_exceeded', $res['code']);
        $retryAfter = (int) $this->header('Retry-After');
        self::assertGreaterThan(0, $retryAfter);
        // Symfony rounds the window end up to a whole second for Retry-After.
        self::assertLessThanOrEqual(181, $retryAfter);
        self::assertNull(self::getContainer()->get('doctrine')->getRepository(Customer::class)->findOneBy(['email' => $email]));
    }

    public function testResendIsRateLimitedPerEmail(): void
    {
        $email = $this->email();
        $this->api('POST', '/api/v1/register', $this->payload($email));
        for ($i = 0; $i < 3; ++$i) {
            $this->api('POST', '/api/v1/register/resend', ['email' => $email]);
            self::assertSame(202, $this->httpStatus());
        }
        $this->api('POST', '/api/v1/register/resend', ['email' => $email]);
        self::assertSame(429, $this->httpStatus());
    }

    public function testDisposableDomainsAndMissingConsentAreRejected(): void
    {
        $res = $this->api('POST', '/api/v1/register', $this->payload('a@sub.mailinator.com'));
        self::assertSame(422, $this->httpStatus());
        self::assertArrayHasKey('email', $res['violations']);

        $res = $this->api('POST', '/api/v1/register', $this->payload($this->email(), ['accept_terms' => false]));
        self::assertSame(422, $this->httpStatus());
        self::assertArrayHasKey('accept_terms', $res['violations']);
    }
}
