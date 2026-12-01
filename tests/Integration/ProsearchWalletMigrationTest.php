<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Wallet\FifoLotAllocator;
use App\Domain\Wallet\LedgerType;
use App\Service\Wallet\WalletService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBus;

final class ProsearchWalletMigrationTest extends TestCase
{
    private const NOW = '2025-01-01 00:00:00';
    private const LATER = '2025-02-01 00:00:00';
    private const EXPIRY = '2027-01-01 00:00:00';
    private const MERGE = 'DoctrineMigrations\\Version20261201095441';

    private Connection $db;
    private Connection $server;
    private string $database;

    protected function setUp(): void
    {
        // Never install the old schema or run trigger DDL on the application's test database.
        $url = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? '';
        self::assertIsString($url);
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
        unset($params['dbname']);
        $this->server = DriverManager::getConnection($params);
        $database = 'prosearch_migration_'.bin2hex(random_bytes(8));
        $this->server->executeStatement('CREATE DATABASE '.$database);
        $this->database = $database;
        $this->db = DriverManager::getConnection(['dbname' => $this->database] + $params);

        $this->migrationFactory()->getMetadataStorage()->ensureInitialized();
        $this->migrate('DoctrineMigrations\\Version20261125110143');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        if (isset($this->database)) {
            $this->server->executeStatement('DROP DATABASE '.$this->database);
        }
        if (isset($this->server)) {
            $this->server->close();
        }
    }

    public function testMergePreservesBothWalletsAndHistoricalLinks(): void
    {
        $this->customer('customer');
        $this->wallet('text-wallet', 'customer', 'text', 90, 15, 100, self::NOW);
        $this->wallet('embedding-wallet', 'customer', 'embedding', 40, 5, 50, self::LATER);
        $this->ledger('1-text-topup', 'text-wallet', 'topup', 100, 100, self::NOW);
        $this->ledger('2-text-usage', 'text-wallet', 'usage', -10, 90, self::NOW);
        $this->ledger('3-embedding-topup', 'embedding-wallet', 'topup', 50, 50, self::LATER);
        $this->ledger('4-embedding-usage', 'embedding-wallet', 'usage', -10, 40, self::LATER);
        $this->lot('text-lot', 'text-wallet', 100, 90, '2027-02-01 00:00:00');
        $this->lot('embedding-lot', 'embedding-wallet', 50, 40, self::EXPIRY, 'topup');
        $this->db->insert('lot_consumption', ['id' => 'consumption', 'credit_lot_id' => 'embedding-lot', 'ledger_entry_id' => '4-embedding-usage', 'amount' => 10]);
        $this->db->insert('topup', ['id' => 'topup', 'customer_id' => 'customer', 'wallet_type' => 'embedding', 'credit_lot_id' => 'embedding-lot', 'package_id' => 'package', 'price_id' => 'price', 'status' => 'completed', 'amount' => 50, 'refunded_amount' => 3, 'created_at' => self::LATER]);
        $this->reservation('text-hold', 'text-wallet', 'held', 15);
        $this->reservation('embedding-hold', 'embedding-wallet', 'held', 5);
        $this->reservation('embedding-closed', 'embedding-wallet', 'settled', 10);
        $this->usage('text', '2-text-usage');
        $this->usage('embedding', '4-embedding-usage');
        $topup = $this->row('topup', 'topup');
        $usage = $this->db->fetchAllAssociative('SELECT * FROM usage_record ORDER BY id');
        $history = $this->db->fetchAllAssociative('SELECT * FROM ledger_entry ORDER BY created_at, id');
        $lots = $this->db->fetchAllAssociative('SELECT * FROM credit_lot ORDER BY expires_at, id');
        $reservations = $this->db->fetchAllAssociative('SELECT * FROM reservation ORDER BY id');

        $this->migrate(self::MERGE, dryRun: true);
        self::assertSame(['embedding', 'text'], $this->db->fetchFirstColumn('SELECT type FROM wallet ORDER BY type'));
        $this->assertStatementRejected("UPDATE ledger_entry SET wallet_id = 'text-wallet' WHERE id = '4-embedding-usage'", 'is immutable');
        $this->migrate(self::MERGE);
        self::assertSame(
            ['ledger_entry_no_delete', 'ledger_entry_no_update', 'lot_consumption_no_delete', 'lot_consumption_no_update'],
            $this->db->fetchFirstColumn('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME'),
        );

        self::assertSame(['text-wallet'], $this->db->fetchFirstColumn('SELECT id FROM wallet'));
        $wallet = $this->row('wallet', 'text-wallet');
        self::assertSame('prosearch', $wallet['type']);
        self::assertSame(130, (int) $wallet['balance']);
        self::assertSame(20, (int) $wallet['reserved']);
        self::assertSame(140, (int) $wallet['balance_after_last_topup']);
        self::assertSame(self::LATER, $wallet['last_topup_at']);

        foreach (array_merge($history, $lots, $reservations) as $original) {
            $table = match (true) {
                isset($original['balance_after']) => 'ledger_entry',
                isset($original['original_amount']) => 'credit_lot',
                default => 'reservation',
            };
            $original['wallet_id'] = 'text-wallet';
            self::assertSame($original, $this->row($table, (string) $original['id']));
        }
        self::assertSame($topup, $this->row('topup', 'topup'));
        self::assertSame($usage, $this->db->fetchAllAssociative('SELECT * FROM usage_record ORDER BY id'));
        self::assertSame(['embedding-lot', 'text-lot'], $this->db->fetchFirstColumn('SELECT id FROM credit_lot ORDER BY expires_at, id'));
        self::assertSame('embedding-lot', $this->row('lot_consumption', 'consumption')['credit_lot_id']);
        self::assertSame(130, (int) $this->db->fetchOne('SELECT SUM(amount) FROM ledger_entry'));
        $last = $this->db->fetchAssociative('SELECT * FROM ledger_entry ORDER BY created_at DESC, id DESC LIMIT 1');
        self::assertIsArray($last);
        self::assertSame(130, (int) $last['balance_after']);
        self::assertSame(0, (int) $last['amount']);
        self::assertSame('wallet_merge', $last['reference_type']);

        foreach (["UPDATE ledger_entry SET amount = 0 WHERE id = '4-embedding-usage'", "DELETE FROM ledger_entry WHERE id = '4-embedding-usage'", "UPDATE lot_consumption SET amount = 0 WHERE id = 'consumption'", "DELETE FROM lot_consumption WHERE id = 'consumption'"] as $sql) {
            $this->assertStatementRejected($sql, 'is immutable');
        }

        $service = new WalletService($this->db, new FifoLotAllocator(), new MockClock(), new MessageBus(), new NullLogger(), ['expiry_months' => 12, 'reservation_ttl_seconds' => 300]);
        self::assertTrue($service->release('embedding-hold'));
        self::assertFalse($service->release('embedding-hold'));
        self::assertSame(15, (int) $this->row('wallet', 'text-wallet')['reserved']);
        $service->debit('text-wallet', 5, LedgerType::Refund, (string) $topup['credit_lot_id'], 'topup', 'topup');
        self::assertSame(35, (int) $this->row('credit_lot', 'embedding-lot')['remaining_amount']);
        self::assertSame(125, (int) $this->row('wallet', 'text-wallet')['balance']);
    }

    public function testDebtUsesFifoAndSingleWalletsKeepTheirIds(): void
    {
        $this->customer('mixed');
        $this->wallet('text', 'mixed', 'text', -45);
        $this->wallet('embedding', 'mixed', 'embedding', 80);
        $this->wallet('canonical', 'mixed', 'prosearch');
        $this->wallet('unrelated', 'mixed', 'other');
        $this->ledger('debt', 'text', 'usage', -45, -45, self::NOW);
        $this->ledger('credit', 'embedding', 'adjustment', 80, 80, self::LATER);
        $this->lot('older', 'embedding', 30, 30, self::EXPIRY);
        $this->lot('newer', 'embedding', 50, 50, '2027-02-01 00:00:00');
        $this->customer('single');
        $this->wallet('embedding-only', 'single', 'embedding');
        $this->customer('already');
        $this->wallet('already-canonical', 'already', 'prosearch');
        $this->customer('unfunded');
        $this->wallet('unfunded-text', 'unfunded', 'text', -9);
        $this->wallet('unfunded-embedding', 'unfunded', 'embedding', 5);
        $this->lot('insufficient', 'unfunded-embedding', 5, 5, self::EXPIRY);

        $this->migrate(self::MERGE);

        self::assertSame(['already-canonical', 'canonical', 'embedding-only', 'unfunded-text', 'unrelated'], $this->db->fetchFirstColumn('SELECT id FROM wallet ORDER BY id'));
        self::assertSame('prosearch', $this->row('wallet', 'embedding-only')['type']);
        self::assertSame('other', $this->row('wallet', 'unrelated')['type']);
        self::assertSame(35, (int) $this->row('wallet', 'canonical')['balance']);
        self::assertSame(-4, (int) $this->row('wallet', 'unfunded-text')['balance']);
        self::assertSame(0, (int) $this->row('credit_lot', 'insufficient')['remaining_amount']);
        self::assertSame(0, (int) $this->row('credit_lot', 'older')['remaining_amount']);
        self::assertSame(35, (int) $this->row('credit_lot', 'newer')['remaining_amount']);
        $allocations = $this->db->fetchAllKeyValue("SELECT c.credit_lot_id, c.amount FROM lot_consumption c JOIN ledger_entry l ON l.id = c.ledger_entry_id WHERE l.reference_type = 'wallet_merge' AND l.wallet_id = 'canonical' ORDER BY c.credit_lot_id");
        self::assertSame(['newer' => 15, 'older' => 30], array_map(intval(...), $allocations));
        self::assertSame(35, (int) $this->db->fetchOne("SELECT SUM(amount) FROM ledger_entry WHERE wallet_id = 'canonical'"));
    }

    public function testFailedMergeRollsBackAndRestoresLedgerGuardBeforeRetry(): void
    {
        $this->customer('customer');
        $this->wallet('text-wallet', 'customer', 'text');
        $this->wallet('embedding-wallet', 'customer', 'embedding', 10);
        $this->ledger('entry', 'embedding-wallet', 'adjustment', 10, 10, self::NOW);
        $this->lot('lot', 'embedding-wallet', 10, 10, self::EXPIRY);
        $this->db->executeStatement("CREATE TRIGGER reject_test_wallet_delete BEFORE DELETE ON wallet FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced wallet merge failure'");

        try {
            $this->migrate(self::MERGE);
            self::fail('Expected migration to fail.');
        } catch (\Doctrine\DBAL\Exception $e) {
            self::assertStringContainsString('forced wallet merge failure', $e->getMessage());
        }

        self::assertSame(['embedding', 'text'], $this->db->fetchFirstColumn('SELECT type FROM wallet ORDER BY type'));
        self::assertSame('embedding-wallet', $this->row('credit_lot', 'lot')['wallet_id']);
        self::assertSame('embedding-wallet', $this->row('ledger_entry', 'entry')['wallet_id']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ledger_entry'));
        $this->assertStatementRejected("UPDATE ledger_entry SET wallet_id = 'text-wallet' WHERE id = 'entry'", 'is immutable');

        $this->db->executeStatement('DROP TRIGGER reject_test_wallet_delete');
        $this->migrate(self::MERGE);
        self::assertSame(['prosearch'], $this->db->fetchFirstColumn('SELECT type FROM wallet'));
        self::assertSame('text-wallet', $this->row('ledger_entry', 'entry')['wallet_id']);
    }

    private function migrationFactory(): DependencyFactory
    {
        $config = new Configuration();
        $config->addMigrationsDirectory('DoctrineMigrations', \dirname(__DIR__, 2).'/migrations');

        return DependencyFactory::fromConnection(new ExistingConfiguration($config), new ExistingConnection($this->db));
    }

    private function migrate(string $target, bool $dryRun = false): void
    {
        $factory = $this->migrationFactory();
        $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion(new Version($target));
        $factory->getMigrator()->migrate($plan, (new MigratorConfiguration())->setDryRun($dryRun));
    }

    private function customer(string $id): void
    {
        $this->db->insert('customer', [
            'id' => $id, 'email' => $id.'@example.com', 'status' => 'active', 'customer_type' => 'consumer', 'name' => $id,
            'terms_version' => '1', 'terms_accepted_at' => self::NOW, 'privacy_version' => '1', 'privacy_accepted_at' => self::NOW,
            'notification_threshold_percent' => 80, 'notify_on_zero' => 1, 'created_at' => self::NOW,
        ]);
    }

    private function wallet(string $id, string $customer, string $type, int $balance = 0, int $reserved = 0, int $baseline = 0, ?string $topup = null): void
    {
        $this->db->insert('wallet', [
            'id' => $id, 'customer_id' => $customer, 'type' => $type, 'balance' => $balance, 'reserved' => $reserved,
            'balance_after_last_topup' => $baseline, 'last_topup_at' => $topup, 'created_at' => self::NOW,
        ]);
    }

    private function ledger(string $id, string $wallet, string $type, int $amount, int $balance, string $created): void
    {
        $this->db->insert('ledger_entry', ['id' => $id, 'wallet_id' => $wallet, 'type' => $type, 'amount' => $amount, 'balance_after' => $balance, 'created_at' => $created, 'metadata' => '{"original": true}']);
    }

    private function lot(string $id, string $wallet, int $original, int $remaining, string $expiry, ?string $topup = null): void
    {
        $this->db->insert('credit_lot', ['id' => $id, 'wallet_id' => $wallet, 'source' => 'topup', 'topup_id' => $topup, 'original_amount' => $original, 'remaining_amount' => $remaining, 'purchased_at' => self::NOW, 'expires_at' => $expiry, 'reminders_sent' => '[]']);
    }

    private function reservation(string $id, string $wallet, string $status, int $amount): void
    {
        $this->db->insert('reservation', ['id' => $id, 'wallet_id' => $wallet, 'amount' => $amount, 'status' => $status, 'request_id' => $id, 'created_at' => self::NOW, 'expires_at' => self::LATER, 'closed_at' => 'held' === $status ? null : self::NOW]);
    }

    private function usage(string $type, string $ledger): void
    {
        $this->db->insert('usage_record', [
            'id' => $type, 'customer_id' => 'customer', 'ledger_entry_id' => $ledger, 'wallet_type' => $type,
            'model' => $type, 'upstream_model' => $type, 'prompt_tokens' => 1, 'completion_tokens' => 0, 'total_tokens' => 1,
            'usage_estimated' => 0, 'cost' => 10, 'upstream_cost' => 1, 'price_snapshot' => '{}', 'request_id' => $type,
            'latency_ms' => 100, 'status' => 'ok', 'stream' => 0, 'created_at' => self::NOW,
        ]);
    }

    /** @return array<string, mixed> */
    private function row(string $table, string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM '.$table.' WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    private function assertStatementRejected(string $sql, string $message): void
    {
        try {
            $this->db->executeStatement($sql);
            self::fail('Expected SQL to fail: '.$sql);
        } catch (\Doctrine\DBAL\Exception $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
