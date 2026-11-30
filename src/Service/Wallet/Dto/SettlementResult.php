<?php

declare(strict_types=1);

namespace App\Service\Wallet\Dto;

final readonly class SettlementResult
{
    public function __construct(
        public string $usageRecordId,
        public ?string $ledgerEntryId,
        public int $charged,
        public int $balanceAfter,
        public int $available,
        public int $shortfall,
    ) {
    }
}
