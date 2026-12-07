<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Pricing\CostBreakdown;
use App\Domain\Wallet\WalletType;
use App\Service\Admin\DashboardQueries;
use App\Service\Billing\BillingQueries;
use App\Service\Ledger\LedgerArchiver;
use App\Service\Maintenance\JobRunner;
use App\Service\Wallet\Dto\UsageData;
use App\Service\Wallet\WalletService;
use App\Tests\Support\Fixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class LedgerArchiverTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Fixtures;

    private Connection $db;
    private WalletService $wallets;
    private LedgerArchiver $archiver;
    private string $customerId;
    private string $walletId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->wallets = self::getContainer()->get(WalletService::class);
        $this->archiver = self::getContainer()->get(LedgerArchiver::class);
        $this->removeFiles();

        // January: top-up + 3 usage bookings (2 models); February: 1 booking.
        self::mockTime('2026-01-10 10:00:00');
        $c = $this->createCustomer();
        $this->customerId = $c['customer']->id;
        $this->topup($this->customerId, WalletType::Prosearch, '10');
        $this->walletId = $this->wallet($this->customerId)['id'];
        $this->use('gpt-oss-120b', 1_000, 500, 600, 300);
        self::mockTime('2026-01-20 12:00:00');
        $this->use('gpt-oss-120b', 2_000, 1_000, 1_200, 600);
        self::mockTime('2026-01-31 23:59:59');
        $this->use('Qwen3-Embedding-8B', 3_000, 0, 900, 300);
        self::mockTime('2026-02-05 08:00:00');
        $this->use('gpt-oss-120b', 100, 50, 60, 30);
    }

    protected function tearDown(): void
    {
        $this->removeFiles();
        parent::tearDown();
    }

    public function testArchivesOldMonthIntoSummaryAndFile(): void
    {
        $from = new \DateTimeImmutable('2026-01-01 00:00:00');
        $to = new \DateTimeImmutable('2026-12-31 23:59:59');
        self::mockTime('2026-08-03 04:00:00'); // detail window 6 months → January is archived, February not yet
        $before = $this->dashboard()->overview($from, $to)['totals'];
        $marginBefore = $this->billing()->marginReport('month', null, null);
        $balance = $this->wallet($this->customerId)['balance'];

        $stats = self::getContainer()->get(JobRunner::class)->run('archive-ledger');
        self::assertSame(3, $stats['ledger_entries']);
        self::assertSame(3, $stats['usage_records']);
        self::assertSame(3, $stats['deleted_ledger_entries']);

        // Summaries per wallet and model
        $sums = $this->db->fetchAllAssociative('SELECT * FROM ledger_summary WHERE wallet_id = ? ORDER BY model', [$this->walletId]);
        self::assertCount(2, $sums);
        [$chat, $embedding] = $sums; // case-insensitive collation: gpt… before Qwen…
        self::assertSame(['2026-01-01', 'Qwen3-Embedding-8B', 1, -900, 3_000, 0, 900, 300], [$embedding['period_start'], $embedding['model'], (int) $embedding['ledger_entries'], (int) $embedding['amount'], (int) $embedding['prompt_tokens'], (int) $embedding['completion_tokens'], (int) $embedding['spend'], (int) $embedding['ovh_cost']]);
        self::assertSame([2, -1_800, 3_000, 1_500, 1_800, 900], [(int) $chat['ledger_entries'], (int) $chat['amount'], (int) $chat['prompt_tokens'], (int) $chat['completion_tokens'], (int) $chat['spend'], (int) $chat['ovh_cost']]);
        self::assertSame(10_000_000 - 1_800, (int) $chat['balance_after']);
        self::assertSame('2026-01-20 12:00:00', $chat['last_entry_at']);

        // Archive file: one line per booking, checksum stored
        $archive = $this->db->fetchAssociative("SELECT * FROM ledger_archive WHERE period_start = '2026-01-01'");
        self::assertIsArray($archive);
        self::assertSame('done', $archive['status']);
        $path = $this->archiver->path((string) $archive['file']);
        self::assertSame($archive['sha256'], hash_file('sha256', $path));
        $lines = array_map(static fn (string $l): array => json_decode($l, true), gzfile($path) ?: []);
        self::assertCount(3, $lines);
        self::assertSame('usage', $lines[0]['ledger_entry']['type']);
        self::assertNotEmpty($lines[0]['lot_consumptions']);
        self::assertSame($lines[0]['ledger_entry']['id'], $lines[0]['usage_record']['ledger_entry_id']);

        // January usage is gone, the top-up and February stay; the wallet is untouched and consistent.
        self::assertSame(['topup', 'usage'], $this->db->fetchFirstColumn('SELECT type FROM ledger_entry WHERE wallet_id = ? ORDER BY created_at', [$this->walletId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM usage_record WHERE customer_id = ? AND ledger_entry_id IS NOT NULL', [$this->customerId]));
        self::assertSame($balance, $this->wallet($this->customerId)['balance']);
        $this->assertWalletConsistent($this->walletId);

        // Reports show the same totals as before.
        $after = $this->dashboard()->overview($from, $to);
        foreach (['billed_requests', 'prompt_tokens', 'completion_tokens', 'spend', 'ovh_cost'] as $k) {
            self::assertSame($before[$k], $after['totals'][$k], $k);
        }
        self::assertSame('2026-02-01T00:00:00+00:00', $after['archived_until']);
        self::assertSame($marginBefore['data'], $this->billing()->marginReport('month', null, null)['data']);
        $byModel = $this->billing()->usageAggregate($this->customerId, 'model', ['from' => null, 'to' => null, 'model' => null, 'api_key_id' => null])['data'];
        self::assertSame(['Qwen3-Embedding-8B', 'gpt-oss-120b'], array_column($byModel, 'model'));
        self::assertSame([1, 3], array_column($byModel, 'billed_requests'));
        $byMonth = $this->billing()->usageAggregate($this->customerId, 'month', ['from' => new \DateTimeImmutable('2026-01-15'), 'to' => null, 'model' => null, 'api_key_id' => null])['data'];
        self::assertSame(['2026-01', '2026-02'], array_column($byMonth, 'month'), 'archived January counts as a whole month');
        self::assertSame([3, 1], array_column($byMonth, 'billed_requests'));
        self::assertSame(['0.002700', '0.000060'], array_column($byMonth, 'cost'));

        // Customer ledger: monthly summary entries in time order, cursor still works.
        $ledger = $this->billing()->ledger($this->customerId, WalletType::Prosearch, null, null, null, null, 10)['data'];
        self::assertSame(['usage', 'usage_summary', 'usage_summary', 'topup'], array_column($ledger, 'type'));
        self::assertSame('Qwen3-Embedding-8B', $ledger[1]['metadata']['model']);
        self::assertSame('2026-01', $ledger[1]['metadata']['period']);
        $page = $this->billing()->ledger($this->customerId, WalletType::Prosearch, null, null, null, $ledger[1]['id'], 10)['data'];
        self::assertSame(['usage_summary', 'topup'], array_column($page, 'type'));

        // A second run changes nothing.
        $again = $this->archiver->archive();
        self::assertSame(0, $again['ledger_entries'] + $again['deleted_ledger_entries']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ledger_summary WHERE wallet_id = ?', [$this->walletId]));
    }

    public function testInterruptedRunIsResumed(): void
    {
        self::mockTime('2026-08-03 04:00:00');
        // Simulate a crash right after the export: summaries and file exist, nothing deleted yet.
        $export = new \ReflectionMethod(LedgerArchiver::class, 'export');
        $export->invoke($this->archiver, new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC')));
        self::assertSame('exported', $this->db->fetchOne("SELECT status FROM ledger_archive WHERE period_start = '2026-01-01'"));
        self::assertSame(4, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ledger_entry WHERE wallet_id = ? AND type = 'usage'", [$this->walletId]));

        $stats = $this->archiver->archive();
        self::assertSame(3, $stats['deleted_ledger_entries']);
        self::assertSame(0, $stats['ledger_entries'], 'not exported twice');
        self::assertSame('done', $this->db->fetchOne("SELECT status FROM ledger_archive WHERE period_start = '2026-01-01'"));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ledger_summary WHERE wallet_id = ?', [$this->walletId]));
        $this->assertWalletConsistent($this->walletId);
    }

    public function testDeletingIsRefusedWhenTheFileWasTamperedWith(): void
    {
        self::mockTime('2026-08-03 04:00:00');
        $export = new \ReflectionMethod(LedgerArchiver::class, 'export');
        $export->invoke($this->archiver, new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC')));
        $file = (string) $this->db->fetchOne("SELECT file FROM ledger_archive WHERE period_start = '2026-01-01'");
        file_put_contents($this->archiver->path($file), 'x', \FILE_APPEND);

        try {
            $this->archiver->archive();
            self::fail('expected checksum error');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('checksum', $e->getMessage());
        }
        self::assertSame(4, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ledger_entry WHERE wallet_id = ? AND type = 'usage'", [$this->walletId]));
    }

    public function testLedgerStaysImmutableOutsideTheArchiveJob(): void
    {
        self::mockTime('2026-08-03 04:00:00');
        $export = new \ReflectionMethod(LedgerArchiver::class, 'export');
        $export->invoke($this->archiver, new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC')));
        $january = (string) $this->db->fetchOne("SELECT id FROM ledger_entry WHERE wallet_id = ? AND type = 'usage' AND created_at < '2026-02-01' LIMIT 1", [$this->walletId]);
        $february = (string) $this->db->fetchOne("SELECT id FROM ledger_entry WHERE wallet_id = ? AND type = 'usage' AND created_at >= '2026-02-01'", [$this->walletId]);
        $topup = (string) $this->db->fetchOne("SELECT id FROM ledger_entry WHERE wallet_id = ? AND type = 'topup'", [$this->walletId]);

        $this->assertDeleteRejected($january, 'without the session variable');
        $this->db->executeStatement('SET @ledger_archive_connection = CONNECTION_ID()');
        try {
            $this->assertDeleteRejected($february, 'month not archived');
            $this->assertDeleteRejected($topup, 'not a usage booking');
            $this->expectException(DbalException::class);
            $this->db->executeStatement('UPDATE ledger_entry SET amount = 0 WHERE id = ?', [$january]);
        } finally {
            $this->db->executeStatement('SET @ledger_archive_connection = NULL');
        }
    }

    public function testArchiveFilesAreDeletedAfterTheRetention(): void
    {
        self::mockTime('2026-08-03 04:00:00');
        $this->archiver->archive();
        $file = $this->archiver->path((string) $this->db->fetchOne("SELECT file FROM ledger_archive WHERE period_start = '2026-01-01'"));
        self::assertFileExists($file);

        self::mockTime('2027-12-31 23:00:00'); // January 2026 is not yet 24 months old
        self::assertSame(0, $this->archiver->purgeFiles());
        self::assertFileExists($file);

        self::mockTime('2028-02-02 04:30:00');
        self::assertSame(['files_deleted' => 1], self::getContainer()->get(JobRunner::class)->run('purge-ledger-archive'));
        self::assertFileDoesNotExist($file);
        self::assertNotNull($this->db->fetchOne("SELECT file_deleted_at FROM ledger_archive WHERE period_start = '2026-01-01'"));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ledger_summary WHERE wallet_id = ?', [$this->walletId]), 'summaries stay');
    }

    private function assertDeleteRejected(string $ledgerId, string $why): void
    {
        try {
            $this->db->executeStatement('DELETE FROM lot_consumption WHERE ledger_entry_id = ?', [$ledgerId]);
            $this->db->executeStatement('DELETE FROM ledger_entry WHERE id = ?', [$ledgerId]);
            self::fail('DELETE must be rejected: '.$why);
        } catch (DbalException $e) {
            self::assertStringContainsString('immutable', $e->getMessage(), $why);
        }
    }

    private function use(string $model, int $prompt, int $completion, int $sell, int $purchase): void
    {
        $this->wallets->settle(null, $this->walletId, new UsageData(
            $this->customerId, null, $model, $model, 'text', 'req_'.bin2hex(random_bytes(4)),
            promptTokens: $prompt, completionTokens: $completion, cost: new CostBreakdown($sell, $purchase, []),
        ));
    }

    private function dashboard(): DashboardQueries
    {
        return self::getContainer()->get(DashboardQueries::class);
    }

    private function billing(): BillingQueries
    {
        return self::getContainer()->get(BillingQueries::class);
    }

    private function removeFiles(): void
    {
        /** @var array{dir: string} $config */
        $config = self::getContainer()->getParameter('app.archive');
        $dir = $config['dir'];
        foreach (glob($dir.'/ledger-*') ?: [] as $f) {
            unlink($f);
        }
    }
}
