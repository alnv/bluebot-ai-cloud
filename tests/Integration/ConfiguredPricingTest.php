<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Domain\Money\MicroCredits;
use App\Domain\Pricing\CostCalculator;
use App\Domain\Pricing\ModelCatalog;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Guards the configured prices (config/packages/app.yaml), not test fixtures: the ProSearch search and
 * indexing (Qwen3-Embedding-8B) are charged at the OVH purchase price × markup_factor.
 */
final class ConfiguredPricingTest extends KernelTestCase
{
    public function testEmbeddingsAreChargedAtThreeTimesTheOvhPurchasePrice(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = new ModelCatalog($container->getParameter('app.models'), $container->getParameter('app.pricing'));
        $model = $catalog->get('Qwen3-Embedding-8B');
        self::assertNotNull($model);

        self::assertSame('3', $model->markupFactor);
        self::assertSame('0.10', $model->costInputPer1m);
        self::assertSame('0.3', $model->sellInputPer1m);

        // 1M tokens: OVH bills 0.10 EUR, the wallet is debited 0.30 EUR
        $cost = (new CostCalculator())->calculate($model, 1_000_000, 0);
        self::assertSame(MicroCredits::fromDecimal('0.10'), $cost->purchase);
        self::assertSame(MicroCredits::fromDecimal('0.30'), $cost->sell);

        // a typical search query (~20 tokens): 2 µC purchase, 6 µC debited
        $query = (new CostCalculator())->calculate($model, 20, 0);
        self::assertSame(2, $query->purchase);
        self::assertSame(6, $query->sell);
    }
}
