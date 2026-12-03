<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

final readonly class LotBalance
{
    public function __construct(
        public string $lotId,
        public int $remaining,
        public \DateTimeImmutable $purchasedAt,
    ) {
    }
}
