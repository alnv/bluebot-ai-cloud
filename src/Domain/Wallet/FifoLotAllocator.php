<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

/**
 * Distributes a debit across credit lots, oldest purchase first (FIFO). Credit does not expire.
 */
final class FifoLotAllocator
{
    /**
     * @param list<LotBalance> $lots
     */
    public function allocate(array $lots, int $amount): LotAllocation
    {
        if ($amount < 0) {
            throw new \InvalidArgumentException('Amount must not be negative.');
        }

        usort($lots, static fn (LotBalance $a, LotBalance $b): int => [$a->purchasedAt, $a->lotId] <=> [$b->purchasedAt, $b->lotId]);

        $parts = [];
        $rest = $amount;
        foreach ($lots as $lot) {
            if (0 === $rest) {
                break;
            }
            if ($lot->remaining <= 0) {
                continue;
            }
            $take = min($lot->remaining, $rest);
            $parts[$lot->lotId] = $take;
            $rest -= $take;
        }

        return new LotAllocation($parts, $rest);
    }
}
