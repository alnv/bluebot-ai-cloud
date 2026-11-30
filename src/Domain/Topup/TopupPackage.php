<?php

declare(strict_types=1);

namespace App\Domain\Topup;

use App\Domain\Wallet\WalletType;

final readonly class TopupPackage
{
    public function __construct(
        public string $id,
        public WalletType $wallet,
        public string $amountEur,
        public int $amountMicro,
        public string $priceId,
    ) {
    }
}
