<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Domain\Money\Decimal;
use App\Domain\Wallet\WalletType;

final class ModelCatalog
{
    /** @var array<string, ModelDefinition> */
    private array $models = [];

    /**
     * @param array<string, array<string, mixed>>            $models  config "app.models"
     * @param array{currency: string, markup_factor: string} $pricing
     */
    public function __construct(array $models, private readonly array $pricing)
    {
        foreach ($models as $id => $cfg) {
            $markup = (string) ($cfg['markup_factor'] ?? $pricing['markup_factor']);
            $this->models[$id] = new ModelDefinition(
                id: $id,
                upstream: (string) $cfg['upstream'],
                wallet: WalletType::from((string) $cfg['wallet']),
                costInputPer1m: Decimal::normalize((string) $cfg['cost_input_per_1m']),
                costOutputPer1m: Decimal::normalize((string) ($cfg['cost_output_per_1m'] ?? '0')),
                markupFactor: Decimal::normalize($markup),
                defaultMaxTokens: (int) ($cfg['default_max_tokens'] ?? 0),
                maxMaxTokens: (int) ($cfg['max_max_tokens'] ?? ($cfg['default_max_tokens'] ?? 0)),
                globalRpm: (int) ($cfg['global_rpm'] ?? 380),
                ownedBy: (string) ($cfg['owned_by'] ?? 'ovhcloud'),
            );
        }
    }

    public function get(string $id): ?ModelDefinition
    {
        return $this->models[$id] ?? null;
    }

    /** @return array<string, ModelDefinition> */
    public function all(): array
    {
        return $this->models;
    }

    /** @return list<ModelDefinition> */
    public function forWallet(WalletType $type): array
    {
        return array_values(array_filter($this->models, static fn (ModelDefinition $m): bool => $m->wallet === $type));
    }

    public function currency(): string
    {
        return $this->pricing['currency'];
    }
}
