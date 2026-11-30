<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

/**
 * "80 % of the credit since the last top-up has been used" ⇔ balance ≤ 20 % of the balance right after the last top-up.
 */
final class ThresholdPolicy
{
    public function isThresholdReached(int $balance, int $balanceAfterLastTopup, int $thresholdPercent): bool
    {
        if ($balanceAfterLastTopup <= 0 || $thresholdPercent <= 0 || $thresholdPercent > 100) {
            return false;
        }

        // balance <= balanceAfterLastTopup * (100 - threshold) / 100, in integers
        return $balance * 100 <= $balanceAfterLastTopup * (100 - $thresholdPercent);
    }

    public function shouldNotifyThreshold(int $balance, int $balanceAfterLastTopup, int $thresholdPercent, bool $alreadyNotified): bool
    {
        return !$alreadyNotified && $this->isThresholdReached($balance, $balanceAfterLastTopup, $thresholdPercent);
    }

    public function shouldNotifyZero(int $balance, bool $enabled, bool $alreadyNotified, bool $hadTopup): bool
    {
        return $enabled && $hadTopup && !$alreadyNotified && $balance <= 0;
    }
}
