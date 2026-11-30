<?php

declare(strict_types=1);

namespace App\Service\Inference;

use App\Domain\Pricing\ModelDefinition;
use App\Service\Wallet\Dto\UsageData;

/** @internal per-request state of InferenceProxy */
final class ProxyContext
{
    public ?string $upstreamHeaderId = null;

    public function __construct(
        public readonly ModelDefinition $model,
        public readonly UsageData $usage,
        public readonly string $reservationId,
        public readonly string $walletId,
        public readonly int $promptEstimate,
        public readonly int|float $startedNs,
    ) {
    }
}
