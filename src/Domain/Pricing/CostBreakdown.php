<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

final readonly class CostBreakdown
{
    /**
     * @param int                   $sell          customer price in micro-credits (rounded)
     * @param int                   $purchase      OVH purchase price in micro-credits (rounded)
     * @param array<string, string> $priceSnapshot prices in EUR per 1M tokens at the time of the request
     */
    public function __construct(
        public int $sell,
        public int $purchase,
        public array $priceSnapshot,
    ) {
    }
}
