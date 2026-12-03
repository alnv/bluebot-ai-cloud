<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Wallet\FifoLotAllocator;
use App\Domain\Wallet\LotBalance;
use PHPUnit\Framework\TestCase;

final class FifoLotAllocatorTest extends TestCase
{
    public function testConsumesOldestPurchaseFirstAcrossSeveralLots(): void
    {
        $lots = [
            new LotBalance('late', 100, new \DateTimeImmutable('2027-12-01')),
            new LotBalance('early', 30, new \DateTimeImmutable('2027-01-01')),
            new LotBalance('middle', 50, new \DateTimeImmutable('2027-06-01')),
        ];
        $allocation = (new FifoLotAllocator())->allocate($lots, 100);

        self::assertSame(['early' => 30, 'middle' => 50, 'late' => 20], $allocation->parts);
        self::assertSame(0, $allocation->shortfall);
        self::assertSame(100, $allocation->covered());
    }

    public function testSkipsEmptyLotsAndReportsShortfall(): void
    {
        $lots = [
            new LotBalance('a', 0, new \DateTimeImmutable('2027-01-01')),
            new LotBalance('b', 40, new \DateTimeImmutable('2027-02-01')),
        ];
        $allocation = (new FifoLotAllocator())->allocate($lots, 55);

        self::assertSame(['b' => 40], $allocation->parts);
        self::assertSame(15, $allocation->shortfall);
    }

    public function testZeroAmountAllocatesNothing(): void
    {
        $allocation = (new FifoLotAllocator())->allocate([new LotBalance('a', 10, new \DateTimeImmutable())], 0);
        self::assertSame([], $allocation->parts);
        self::assertSame(0, $allocation->shortfall);
    }

    public function testSamePurchaseTimeIsOrderedById(): void
    {
        $date = new \DateTimeImmutable('2027-01-01');
        $allocation = (new FifoLotAllocator())->allocate([new LotBalance('b', 10, $date), new LotBalance('a', 10, $date)], 15);
        self::assertSame(['a' => 10, 'b' => 5], $allocation->parts);
    }
}
