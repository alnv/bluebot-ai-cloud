<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Money\MicroCredits;
use App\Domain\Pricing\CostBreakdown;
use App\Domain\Wallet\WalletType;
use App\Entity\Topup;
use App\Service\Wallet\Dto\UsageData;
use App\Service\Wallet\WalletService;
use App\Tests\Support\ApiTestCase;
use Doctrine\ORM\EntityManagerInterface;

final class DashboardTest extends ApiTestCase
{
    private const PASSWORD = 'dashboard-test-password';

    public function testDashboardRequiresLogin(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/dashboard');
        $this->client->followRedirect();
        self::assertResponseRedirects('/dashboard/login');

        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/dashboard/login');

        $this->client->request('GET', '/dashboard/api/overview');
        self::assertResponseRedirects('/dashboard/login');

        $this->client->request('GET', '/dashboard/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="password"]');
        self::assertStringContainsString("frame-ancestors 'none'", (string) $this->header('Content-Security-Policy'));
    }

    public function testWrongPasswordAndMissingCsrfAreRejected(): void
    {
        $this->login('wrong-password-123');
        self::assertResponseRedirects('/dashboard/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Ungültiges Passwort');

        $this->client->request('POST', '/dashboard/login', ['password' => self::PASSWORD, '_csrf_token' => 'invalid']);
        self::assertResponseRedirects('/dashboard/login');
        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/dashboard/login');
    }

    public function testLoginShowsDashboardAndLogoutEndsSession(): void
    {
        $this->login(self::PASSWORD);
        self::assertResponseRedirects('/dashboard');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#customers');

        $this->client->submit($crawler->filter('nav form')->form());
        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/dashboard/login');
    }

    public function testOverviewAggregatesDepositsSpendAndOvhCosts(): void
    {
        $c = $this->createCustomer();
        $customer = $c['customer'];
        $container = static::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $container->get(EntityManagerInterface::class);
        $topup = new Topup($customer, 'prosearch', 'prosearch_25', MicroCredits::fromDecimal('25'), 'pri_prosearch_25', new \DateTimeImmutable());
        $topup->status = Topup::PARTIALLY_REFUNDED;
        $topup->refundedAmount = MicroCredits::fromDecimal('5');
        $topup->completedAt = new \DateTimeImmutable();
        $em->persist($topup);
        $em->flush();
        $this->topup($customer->id, WalletType::Prosearch, '20');

        /** @var WalletService $wallets */
        $wallets = $container->get(WalletService::class);
        $w = $this->wallet($customer->id);
        // 1000 in / 500 out tokens: OVH 0.08/0.40 per 1M → 280 µC; sold at factor 2 → 560 µC
        $wallets->settle($wallets->reserve($w['id'], 560, null, 'r1'), $w['id'], new UsageData(
            $customer->id, null, 'gpt-oss-120b', 'gpt-oss-120b', 'text', 'r1',
            promptTokens: 1000, completionTokens: 500, cost: new CostBreakdown(560, 280, []),
        ));

        $this->login(self::PASSWORD);
        $data = $this->api('GET', '/dashboard/api/overview?from=2000-01-01&to=2100-01-01');
        self::assertSame(200, $this->httpStatus());

        $row = array_values(array_filter($data['customers'], static fn (array $x): bool => $x['id'] === $customer->id))[0];
        self::assertSame(1, $row['topups']);
        self::assertSame(20_000_000, $row['deposits']);   // 25 − 5 refunded
        self::assertSame(5_000_000, $row['refunds']);
        self::assertSame(560, $row['spend']);
        self::assertSame(280, $row['ovh_cost']);
        self::assertSame(560, $row['factor_cost']);       // 280 × configured factor 2
        self::assertSame(280, $row['margin']);
        self::assertEquals(2.0, $row['effective_factor']);
        self::assertSame(20_000_000 - 560, $row['balance']);
        self::assertSame('gpt-oss-120b', $row['products'][0]['model']);

        $product = array_values(array_filter($data['products'], static fn (array $p): bool => 'gpt-oss-120b' === $p['model']))[0];
        self::assertSame('2', $product['markup_factor']);
        self::assertGreaterThanOrEqual(560, $product['spend']);

        $package = array_values(array_filter($data['packages'], static fn (array $p): bool => 'prosearch_25' === $p['id']))[0];
        self::assertGreaterThanOrEqual(1, $package['count']);

        $this->api('GET', '/dashboard/api/overview?from=2026-02-01&to=2026-01-01');
        self::assertSame(400, $this->httpStatus());
    }

    private function login(string $password): void
    {
        $crawler = $this->client->request('GET', '/dashboard/login');
        $form = $crawler->selectButton('Anmelden')->form(['password' => $password]);
        $this->client->submit($form);
    }
}
