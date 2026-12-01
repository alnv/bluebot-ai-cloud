<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Money\Decimal;
use App\Domain\Money\MicroCredits;
use App\Domain\Pricing\CostCalculator;
use App\Domain\Pricing\ModelCatalog;
use PHPUnit\Framework\TestCase;

final class CostCalculatorTest extends TestCase
{
    private ModelCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = new ModelCatalog([
            'gpt-oss-120b' => ['upstream' => 'gpt-oss-120b', 'inference_type' => 'text', 'cost_input_per_1m' => '0.08', 'cost_output_per_1m' => '0.40', 'default_max_tokens' => 4096],
            'Qwen3-Embedding-8B' => ['upstream' => 'Qwen3-Embedding-8B', 'inference_type' => 'embedding', 'cost_input_per_1m' => '0.10'],
            'premium' => ['upstream' => 'x', 'inference_type' => 'text', 'cost_input_per_1m' => '1', 'cost_output_per_1m' => '2', 'markup_factor' => '2'],
        ], ['currency' => 'EUR', 'markup_factor' => '1.5']);
    }

    public function testSellPriceIsPurchasePricePlusFiftyPercent(): void
    {
        $text = $this->catalog->get('gpt-oss-120b');
        $emb = $this->catalog->get('Qwen3-Embedding-8B');
        self::assertNotNull($text);
        self::assertNotNull($emb);
        self::assertSame('0.12', $text->sellInputPer1m);
        self::assertSame('0.6', $text->sellOutputPer1m);
        self::assertSame('0.15', $emb->sellInputPer1m);
        self::assertSame('0', $emb->sellOutputPer1m);
    }

    public function testPerModelMarkupOverride(): void
    {
        $m = $this->catalog->get('premium');
        self::assertNotNull($m);
        self::assertSame('2', $m->sellInputPer1m);
        self::assertSame('4', $m->sellOutputPer1m);
    }

    public function testOneMillionTokensCostExactlyTheListPrice(): void
    {
        $model = $this->catalog->get('gpt-oss-120b');
        self::assertNotNull($model);
        $cost = (new CostCalculator())->calculate($model, 1_000_000, 1_000_000);
        self::assertSame(MicroCredits::fromDecimal('0.72'), $cost->sell);      // 0.12 + 0.60
        self::assertSame(MicroCredits::fromDecimal('0.48'), $cost->purchase);  // 0.08 + 0.40
        self::assertSame('1.5', $cost->priceSnapshot['markup_factor']);
        self::assertSame('0.08', $cost->priceSnapshot['cost_input_per_1m']);
    }

    public function testRoundsHalfUpToWholeMicroCredits(): void
    {
        $model = $this->catalog->get('gpt-oss-120b');
        self::assertNotNull($model);
        $calc = new CostCalculator();
        // 73 × 0.12 + 110 × 0.6 = 8.76 + 66 = 74.76 µC → 75
        self::assertSame(75, $calc->calculate($model, 73, 110)->sell);
        // 1 × 0.12 = 0.12 → 0 ; 5 × 0.12 = 0.6 → 1 ; 25 × 0.12 = 3.0 → 3 ; 0.5 boundary: 25 × 0.1 = 2.5 → 3 (purchase embeddings)
        self::assertSame(0, $calc->calculate($model, 1, 0)->sell);
        self::assertSame(1, $calc->calculate($model, 5, 0)->sell);
        $emb = $this->catalog->get('Qwen3-Embedding-8B');
        self::assertNotNull($emb);
        self::assertSame(3, $calc->calculate($emb, 25, 0)->purchase);
        self::assertSame(4, $calc->calculate($emb, 25, 0)->sell); // 3.75
    }

    public function testDecimalRounding(): void
    {
        self::assertSame('3', Decimal::roundHalfUp('2.5'));
        self::assertSame('2', Decimal::roundHalfUp('2.4999999999'));
        self::assertSame('-3', Decimal::roundHalfUp('-2.5'));
        self::assertSame('0', Decimal::roundHalfUp('0.49'));
        self::assertSame(25_000_000, MicroCredits::fromDecimal('25'));
        self::assertSame(2_500_000, MicroCredits::fromMinorUnits('250'));
        self::assertSame('24.999988', MicroCredits::toDecimal(24_999_988));
        self::assertSame('-0.000001', MicroCredits::toDecimal(-1));
    }

    public function testRejectsFloatsDisguisedAsGarbage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::normalize('1e3');
    }
}
