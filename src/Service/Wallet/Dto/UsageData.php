<?php

declare(strict_types=1);

namespace App\Service\Wallet\Dto;

use App\Domain\Pricing\CostBreakdown;

final class UsageData
{
    public function __construct(
        public string $customerId,
        public ?string $apiKeyId,
        public string $model,
        public string $upstreamModel,
        public string $walletType,
        public string $requestId,
        public bool $stream = false,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public bool $usageEstimated = false,
        public ?CostBreakdown $cost = null,
        public ?string $upstreamRequestId = null,
        public int $latencyMs = 0,
        public string $status = 'success',
        public ?int $upstreamStatus = null,
        // Customer notification settings (known from API-key auth). Lets settle() skip the threshold check message
        // when no notification can be due; null = unknown, settle() reads them from the customer row.
        public ?int $notificationThresholdPercent = null,
        public ?bool $notifyOnZero = null,
    ) {
    }
}
