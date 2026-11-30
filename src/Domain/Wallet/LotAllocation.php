<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

final readonly class LotAllocation
{
    /**
     * @param array<string, int> $parts     lotId => consumed amount
     * @param int                $shortfall amount that could not be covered by any lot
     */
    public function __construct(
        public array $parts,
        public int $shortfall,
    ) {
    }

    public function covered(): int
    {
        return array_sum($this->parts);
    }
}
