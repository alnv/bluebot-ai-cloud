<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Domain\Money\Decimal;
use App\Domain\Wallet\WalletType;

final readonly class ModelDefinition
{
    public string $sellInputPer1m;
    public string $sellOutputPer1m;

    public function __construct(
        public string $id,
        public string $upstream,
        public WalletType $wallet,
        public string $costInputPer1m,
        public string $costOutputPer1m,
        public string $markupFactor,
        public int $defaultMaxTokens,
        public int $maxMaxTokens,
        public int $globalRpm,
        public string $ownedBy,
    ) {
        $this->sellInputPer1m = Decimal::trim(Decimal::mul($costInputPer1m, $markupFactor));
        $this->sellOutputPer1m = Decimal::trim(Decimal::mul($costOutputPer1m, $markupFactor));
    }
}
