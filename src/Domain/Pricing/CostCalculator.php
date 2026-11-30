<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Domain\Money\Decimal;

/**
 * 1 EUR = 10^6 µC and prices are per 10^6 tokens ⇒ the price per token in µC equals the EUR price per 1M tokens.
 * cost_µC = round_half_up(prompt × price_in + completion × price_out).
 */
final class CostCalculator
{
    public function calculate(ModelDefinition $model, int $promptTokens, int $completionTokens): CostBreakdown
    {
        if ($promptTokens < 0 || $completionTokens < 0) {
            throw new \InvalidArgumentException('Token counts must not be negative.');
        }

        $sell = $this->price($promptTokens, $model->sellInputPer1m, $completionTokens, $model->sellOutputPer1m);
        $purchase = $this->price($promptTokens, $model->costInputPer1m, $completionTokens, $model->costOutputPer1m);

        return new CostBreakdown($sell, $purchase, [
            'currency_unit' => 'EUR per 1M tokens',
            'cost_input_per_1m' => $model->costInputPer1m,
            'cost_output_per_1m' => $model->costOutputPer1m,
            'markup_factor' => $model->markupFactor,
            'sell_input_per_1m' => $model->sellInputPer1m,
            'sell_output_per_1m' => $model->sellOutputPer1m,
        ]);
    }

    /** Upper bound for a reservation. */
    public function maxCost(ModelDefinition $model, int $estimatedPromptTokens, int $maxCompletionTokens): int
    {
        return $this->calculate($model, $estimatedPromptTokens, $maxCompletionTokens)->sell;
    }

    private function price(int $in, string $pIn, int $out, string $pOut): int
    {
        $sum = Decimal::add(Decimal::mul((string) $in, $pIn), Decimal::mul((string) $out, $pOut));

        return (int) Decimal::roundHalfUp($sum);
    }
}
