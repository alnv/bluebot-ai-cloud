<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Money\MicroCredits;
use App\Domain\Pricing\CostBreakdown;
use App\Domain\Wallet\LedgerType;
use App\Domain\Wallet\WalletType;
use App\Service\Maintenance\JobRunner;
use App\Service\Wallet\Dto\UsageData;
use App\Service\Wallet\WalletService;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class WalletServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Fixtures;

    private WalletService $wallets;
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->wallets = self::getContainer()->get(WalletService::class);
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
    }

    private function usage(string $customerId, int $cost): UsageData
    {
        return new UsageData($customerId, null, 'gpt-oss-120b', 'gpt-oss-120b', 'text', 'req_test', cost: new CostBreakdown($cost, intdiv($cost * 2, 3), []), promptTokens: 10, completionTokens: 5);
    }

    public function testReserveSettleAndRelease(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        $w = $this->wallet($c['customer']->id);

        $res = $this->wallets->reserve($w['id'], 600_000, null, 'req_1');
        self::assertNotNull($res);
        self::assertSame(600_000, $this->wallet($c['customer']->id)['reserved']);
        self::assertNull($this->wallets->reserve($w['id'], 400_001, null, 'req_2'), 'available = 1.0 - 0.6');

        $result = $this->wallets->settle($res, $w['id'], $this->usage($c['customer']->id, 123_456));
        self::assertSame(1_000_000 - 123_456, $result->balanceAfter);
        self::assertSame(1_000_000 - 123_456, $result->available);
        $after = $this->wallet($c['customer']->id);
        self::assertSame(0, $after['reserved']);
        self::assertSame(876_544, $after['balance']);

        $res2 = $this->wallets->reserve($w['id'], 500_000, null, 'req_3');
        self::assertNotNull($res2);
        self::assertTrue($this->wallets->release($res2));
        self::assertFalse($this->wallets->release($res2), 'idempotent');
        self::assertSame(0, $this->wallet($c['customer']->id)['reserved']);

        $usage = $this->db->fetchAssociative('SELECT * FROM usage_record WHERE id = ?', [$result->usageRecordId]);
        self::assertIsArray($usage);
        self::assertSame(123_456, (int) $usage['cost']);
        self::assertSame(82_304, (int) $usage['upstream_cost']);
        self::assertNotNull($usage['ledger_entry_id']);
        $this->assertWalletConsistent($w['id']);
    }

    public function testEmptyWalletCannotReserve(): void
    {
        $c = $this->createCustomer();
        self::assertNull($this->wallets->reserve($this->wallet($c['customer']->id)['id'], 1, null, 'r'));
    }

    public function testFifoConsumptionAcrossLotsIsRecorded(): void
    {
        self::mockTime('2026-11-25 10:00:00');
        $c = $this->createCustomer();
        $late = $this->topup($c['customer']->id, WalletType::Prosearch, '10', new \DateTimeImmutable('2027-11-25 10:00:00'));
        $early = $this->topup($c['customer']->id, WalletType::Prosearch, '0.5', new \DateTimeImmutable('2027-01-01 00:00:00'));
        $w = $this->wallet($c['customer']->id);

        $res = $this->wallets->reserve($w['id'], 2_000_000, null, 'r');
        $result = $this->wallets->settle($res, $w['id'], $this->usage($c['customer']->id, 800_000));

        $parts = $this->db->fetchAllKeyValue('SELECT credit_lot_id, amount FROM lot_consumption WHERE ledger_entry_id = ?', [$result->ledgerEntryId]);
        self::assertEquals([$early => 500_000, $late => 300_000], array_map('intval', $parts));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT remaining_amount FROM credit_lot WHERE id = ?', [$early]));
        self::assertSame(9_700_000, (int) $this->db->fetchOne('SELECT remaining_amount FROM credit_lot WHERE id = ?', [$late]));
        $this->assertWalletConsistent($w['id']);
    }

    public function testCostAboveReservationCreatesDebtWhichNextTopupSettles(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '0.1');
        $w = $this->wallet($c['customer']->id);
        $res = $this->wallets->reserve($w['id'], 100_000, null, 'r');
        $result = $this->wallets->settle($res, $w['id'], $this->usage($c['customer']->id, 150_000));
        self::assertSame(50_000, $result->shortfall);
        self::assertSame(-50_000, $this->wallet($c['customer']->id)['balance']);
        self::assertNull($this->wallets->reserve($w['id'], 1, null, 'r2'), 'negative balance blocks requests');

        $lot = $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        self::assertSame(950_000, $this->wallet($c['customer']->id)['balance']);
        self::assertSame(950_000, (int) $this->db->fetchOne('SELECT remaining_amount FROM credit_lot WHERE id = ?', [$lot]));
        $this->assertWalletConsistent($w['id']);
    }

    public function testExpiryJobBooksRemainingAmount(): void
    {
        self::mockTime('2026-01-01 00:00:00');
        $c = $this->createCustomer();
        $lot = $this->topup($c['customer']->id, WalletType::Prosearch, '10'); // expires 2027-01-01
        $other = $this->topup($c['customer']->id, WalletType::Prosearch, '5', new \DateTimeImmutable('2027-06-01'));
        $w = $this->wallet($c['customer']->id);
        $this->wallets->settle($this->wallets->reserve($w['id'], 3_000_000, null, 'r'), $w['id'], $this->usage($c['customer']->id, 3_000_000));
        self::assertSame('2027-01-01 00:00:00', $this->db->fetchOne('SELECT expires_at FROM credit_lot WHERE id = ?', [$lot]));

        self::mockTime('2026-12-31 23:59:59');
        self::assertSame(['lots' => 0, 'amount' => 0], self::getContainer()->get(JobRunner::class)->run('expire-lots'));

        self::mockTime('2027-01-01 00:00:01');
        self::assertSame(['lots' => 1, 'amount' => 7_000_000], self::getContainer()->get(JobRunner::class)->run('expire-lots'));
        self::assertSame(['lots' => 0, 'amount' => 0], self::getContainer()->get(JobRunner::class)->run('expire-lots'), 'idempotent');

        self::assertSame(5_000_000, $this->wallet($c['customer']->id)['balance']);
        $entry = $this->db->fetchAssociative("SELECT * FROM ledger_entry WHERE wallet_id = ? AND type = 'expiry'", [$w['id']]);
        self::assertIsArray($entry);
        self::assertSame(-7_000_000, (int) $entry['amount']);
        self::assertSame(5_000_000, (int) $this->db->fetchOne('SELECT remaining_amount FROM credit_lot WHERE id = ?', [$other]));
        $this->assertWalletConsistent($w['id']);
    }

    public function testRefundIsBookedAgainstItsLotAndMayGoNegative(): void
    {
        $c = $this->createCustomer();
        $lot = $this->topup($c['customer']->id, WalletType::Prosearch, '10');
        $w = $this->wallet($c['customer']->id);
        $this->wallets->settle($this->wallets->reserve($w['id'], 8_000_000, null, 'r'), $w['id'], $this->usage($c['customer']->id, 8_000_000));

        $this->wallets->debit($w['id'], 10_000_000, LedgerType::Chargeback, $lot, 'paddle_adjustment', 'adj_1');
        self::assertSame(-8_000_000, $this->wallet($c['customer']->id)['balance']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT remaining_amount FROM credit_lot WHERE id = ?', [$lot]));
        $this->assertWalletConsistent($w['id']);
    }

    public function testOrphanedReservationsAreReleased(): void
    {
        self::mockTime('2026-11-25 10:00:00');
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        $w = $this->wallet($c['customer']->id);
        $this->wallets->reserve($w['id'], 500_000, null, 'r');
        self::mockTime('2026-11-25 10:14:00');
        self::assertSame(0, $this->wallets->releaseOrphans());
        self::mockTime('2026-11-25 10:15:01');
        self::assertSame(1, $this->wallets->releaseOrphans());
        self::assertSame(0, $this->wallet($c['customer']->id)['reserved']);
    }

    public function testLedgerIsImmutable(): void
    {
        $c = $this->createCustomer();
        $this->topup($c['customer']->id, WalletType::Prosearch, '1');
        $this->expectExceptionMessageMatches('/immutable/');
        $this->db->executeStatement('UPDATE ledger_entry SET amount = 999');
    }

    public function testMicroCreditsHelpers(): void
    {
        self::assertSame('0.000075', MicroCredits::toDecimal(75));
    }
}
