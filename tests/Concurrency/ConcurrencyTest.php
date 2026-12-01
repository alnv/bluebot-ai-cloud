<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Parallel processes must never overdraw a wallet (real MySQL, committed data, no DAMA transaction).
 */
final class ConcurrencyTest extends TestCase
{
    public static function connection(): Connection
    {
        $url = (string) ($_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL'));
        if ('' === $url) {
            (new \Symfony\Component\Dotenv\Dotenv())->bootEnv(\dirname(__DIR__, 2).'/.env', 'test');
            $url = (string) $_SERVER['DATABASE_URL'];
        }
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse($url);
        $params['dbname'] = ($params['dbname'] ?? 'app').'_test';

        return DriverManager::getConnection($params);
    }

    public function testParallelRequestsCannotOverdrawTheWallet(): void
    {
        $db = self::connection();
        $customerId = Uuid::v7()->toRfc4122();
        $walletId = Uuid::v7()->toRfc4122();
        $now = gmdate('Y-m-d H:i:s');
        $db->insert('customer', [
            'id' => $customerId, 'email' => 'conc'.Uuid::v4()->toBase58().'@example.com', 'status' => 'active', 'customer_type' => 'consumer', 'name' => 'Concurrency',
            'terms_version' => 't', 'terms_accepted_at' => $now, 'privacy_version' => 'p', 'privacy_accepted_at' => $now,
            'notification_threshold_percent' => 80, 'notify_on_zero' => 1, 'created_at' => $now,
        ]);
        $db->insert('wallet', ['id' => $walletId, 'customer_id' => $customerId, 'type' => 'prosearch', 'balance' => 1_000_000, 'reserved' => 0, 'balance_after_last_topup' => 1_000_000, 'created_at' => $now]);
        // two lots → settlement has to lock and split across lots
        foreach ([[400_000, '+6 months'], [600_000, '+12 months']] as [$amount, $expiry]) {
            $db->insert('credit_lot', ['id' => Uuid::v7()->toRfc4122(), 'wallet_id' => $walletId, 'source' => 'topup', 'original_amount' => $amount, 'remaining_amount' => $amount, 'purchased_at' => $now, 'expires_at' => gmdate('Y-m-d H:i:s', strtotime($expiry)), 'reminders_sent' => '[]']);
        }
        $db->insert('ledger_entry', ['id' => Uuid::v7()->toRfc4122(), 'wallet_id' => $walletId, 'type' => 'topup', 'amount' => 1_000_000, 'balance_after' => 1_000_000, 'reference_type' => 'test', 'reference_id' => 'conc', 'metadata' => '{}', 'created_at' => $now]);

        $workers = 8;
        $processes = [];
        $outputs = [];
        for ($i = 0; $i < $workers; ++$i) {
            $process = proc_open([\PHP_BINARY, __DIR__.'/worker.php', $walletId, '30', '70000'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $processes[] = $process;
            $outputs[$i] = $pipes;
        }
        $ok = 0;
        foreach ($processes as $i => $process) {
            $out = stream_get_contents($outputs[$i][1]);
            $err = stream_get_contents($outputs[$i][2]);
            self::assertSame(0, proc_close($process), (string) $err);
            $result = json_decode((string) $out, true);
            self::assertIsArray($result, (string) $out.$err);
            $ok += $result['ok'];
        }

        $wallet = $db->fetchAssociative('SELECT balance, reserved FROM wallet WHERE id = ?', [$walletId]);
        self::assertIsArray($wallet);
        self::assertSame(0, (int) $wallet['reserved'], 'all reservations closed');
        self::assertGreaterThanOrEqual(0, (int) $wallet['balance'], 'never negative');
        // 1.0 € / 0.07 € = 14 successful charges at most
        self::assertSame(14, $ok);
        self::assertSame(1_000_000 - 14 * 70_000, (int) $wallet['balance']);
        self::assertSame((int) $wallet['balance'], (int) $db->fetchOne('SELECT SUM(amount) FROM ledger_entry WHERE wallet_id = ?', [$walletId]));
        self::assertSame((int) $wallet['balance'], (int) $db->fetchOne('SELECT SUM(remaining_amount) FROM credit_lot WHERE wallet_id = ?', [$walletId]));
        self::assertSame(14, (int) $db->fetchOne('SELECT COUNT(*) FROM usage_record WHERE customer_id = ? AND cost > 0', [$customerId]));
    }
}
