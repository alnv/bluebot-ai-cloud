<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Money\MicroCredits;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\WalletType;
use App\Entity\Customer;
use App\Service\Account\ApiKeyService;
use App\Service\Wallet\WalletService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Test data helpers shared by integration and functional tests.
 */
trait Fixtures
{
    abstract protected static function getContainer(): ContainerInterface;

    /**
     * @param list<string>|null $scopes
     *
     * @return array{customer: Customer, key: string, key_id: string}
     */
    protected function createCustomer(?array $scopes = null, string $type = Customer::TYPE_CONSUMER): array
    {
        $c = static::getContainer();
        /** @var EntityManagerInterface $em */
        $em = $c->get(EntityManagerInterface::class);
        $customer = new Customer('t'.Uuid::v4()->toBase58().'@example.com', $type, 'Test Customer', '2026-11', '2026-11', new \DateTimeImmutable());
        $customer->status = Customer::STATUS_ACTIVE;
        if (Customer::TYPE_BUSINESS === $type) {
            $customer->companyName = 'Test GmbH';
            $customer->vatId = 'DE123456789';
        }
        $em->persist($customer);
        [$key, $plain] = $c->get(ApiKeyService::class)->create($customer, 'test', $scopes);
        $c->get(WalletService::class)->createWallets($customer->id);

        return ['customer' => $customer, 'key' => $plain, 'key_id' => $key->id];
    }

    protected function topup(string $customerId, WalletType $type, string $eur): string
    {
        $wallets = static::getContainer()->get(WalletService::class);
        $wallet = $wallets->getWallet($customerId, $type);

        return $wallets->credit($wallet['id'], MicroCredits::fromDecimal($eur), LedgerType::Topup, 'topup', null, 'test', Uuid::v4()->toRfc4122())['lot_id'];
    }

    /** @return array{id: string, balance: int, reserved: int, balance_after_last_topup: int, threshold_notified_at: ?string, zero_notified_at: ?string} */
    protected function wallet(string $customerId, WalletType $type = WalletType::Prosearch): array
    {
        return static::getContainer()->get(WalletService::class)->getWallet($customerId, $type);
    }

    /** Asserts the core invariant: balance = Σ remaining(active lots) − debt and ledger sum = balance. */
    protected function assertWalletConsistent(string $walletId): void
    {
        $db = static::getContainer()->get('doctrine.dbal.default_connection');
        $balance = (int) $db->fetchOne('SELECT balance FROM wallet WHERE id = ?', [$walletId]);
        $lots = (int) $db->fetchOne('SELECT COALESCE(SUM(remaining_amount), 0) FROM credit_lot WHERE wallet_id = ? AND expired_at IS NULL', [$walletId]);
        // Archived usage bookings are only kept as monthly sums.
        $ledger = (int) $db->fetchOne('SELECT COALESCE(SUM(amount), 0) FROM ledger_entry WHERE wallet_id = ?', [$walletId])
            + (int) $db->fetchOne('SELECT COALESCE(SUM(amount), 0) FROM ledger_summary WHERE wallet_id = ?', [$walletId]);
        $last = $db->fetchOne('SELECT balance_after FROM (SELECT id, balance_after FROM ledger_entry WHERE wallet_id = ? UNION ALL SELECT id, balance_after FROM ledger_summary WHERE wallet_id = ?) x ORDER BY id DESC LIMIT 1', [$walletId, $walletId]);
        \PHPUnit\Framework\Assert::assertSame($ledger, $balance, 'Σ ledger = balance');
        if (false !== $last) {
            \PHPUnit\Framework\Assert::assertSame((int) $last, $balance, 'last balance_after = balance');
        }
        \PHPUnit\Framework\Assert::assertSame($balance >= 0 ? $balance : 0, $balance >= 0 ? $lots : 0, 'Σ active lots = balance (if not in debt)');
    }
}
