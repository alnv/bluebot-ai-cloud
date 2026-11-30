<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Wallet\ThresholdPolicy;
use PHPUnit\Framework\TestCase;

final class ThresholdPolicyTest extends TestCase
{
    public function testEightyPercentOfCreditSinceLastTopupUsed(): void
    {
        $p = new ThresholdPolicy();
        // 25 € after top-up → notify at ≤ 5 €
        self::assertFalse($p->isThresholdReached(5_000_001, 25_000_000, 80));
        self::assertTrue($p->isThresholdReached(5_000_000, 25_000_000, 80));
        self::assertTrue($p->isThresholdReached(0, 25_000_000, 80));
        self::assertTrue($p->isThresholdReached(-10, 25_000_000, 80));
    }

    public function testCustomThreshold(): void
    {
        $p = new ThresholdPolicy();
        self::assertFalse($p->isThresholdReached(51, 100, 50));
        self::assertTrue($p->isThresholdReached(50, 100, 50));
    }

    public function testNotifiesOnlyOnceUntilReset(): void
    {
        $p = new ThresholdPolicy();
        self::assertTrue($p->shouldNotifyThreshold(1, 100, 80, false));
        self::assertFalse($p->shouldNotifyThreshold(1, 100, 80, true), 'already notified');
        // after the next top-up the flag is reset (alreadyNotified=false) and the base changes
        self::assertFalse($p->shouldNotifyThreshold(101, 101 + 100, 80, false));
    }

    public function testNoNotificationWithoutTopup(): void
    {
        $p = new ThresholdPolicy();
        self::assertFalse($p->shouldNotifyThreshold(0, 0, 80, false));
        self::assertFalse($p->shouldNotifyZero(0, true, false, false));
        self::assertTrue($p->shouldNotifyZero(0, true, false, true));
        self::assertFalse($p->shouldNotifyZero(0, false, false, true), 'disabled');
        self::assertFalse($p->shouldNotifyZero(0, true, true, true), 'already sent');
        self::assertFalse($p->shouldNotifyZero(1, true, false, true));
    }
}
