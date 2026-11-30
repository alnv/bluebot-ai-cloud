<?php

declare(strict_types=1);

/*
 * Child process for ConcurrencyTest: hammers one wallet with reserve → settle cycles.
 * Usage: php worker.php <walletId> <iterations> <amount>
 */

use App\Domain\Pricing\CostBreakdown;
use App\Domain\Wallet\FifoLotAllocator;
use App\Service\Wallet\Dto\UsageData;
use App\Service\Wallet\WalletService;
use App\Tests\Concurrency\ConcurrencyTest;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBus;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $walletId, $iterations, $amount] = $argv;
$db = ConcurrencyTest::connection();
$customerId = (string) $db->fetchOne('SELECT customer_id FROM wallet WHERE id = ?', [$walletId]);
$service = new WalletService($db, new FifoLotAllocator(), new NativeClock(), new MessageBus(), new NullLogger(), ['expiry_months' => 12, 'reservation_ttl_seconds' => 900]);

$ok = 0;
$rejected = 0;
for ($i = 0; $i < (int) $iterations; ++$i) {
    $reservation = $service->reserve($walletId, (int) $amount, null, 'conc_'.getmypid().'_'.$i);
    if (null === $reservation) {
        ++$rejected;
        continue;
    }
    usleep(random_int(0, 3000)); // simulated upstream latency
    if (0 === $i % 5) {
        $service->release($reservation); // some requests fail upstream
        continue;
    }
    $service->settle($reservation, $walletId, new UsageData($customerId, null, 'gpt-oss-120b', 'gpt-oss-120b', 'text', 'conc', cost: new CostBreakdown((int) $amount, 0, [])));
    ++$ok;
}
echo json_encode(['ok' => $ok, 'rejected' => $rejected]), PHP_EOL;
