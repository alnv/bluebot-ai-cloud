<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Billing;

use App\Service\Billing\TopupService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutUrlTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'trailing slash of APP_PUBLIC_URL' => ['https://ai-cloud.example.org//checkout', 'https://ai-cloud.example.org/checkout'];
        yield 'already clean' => ['https://ai-cloud.example.org/checkout', 'https://ai-cloud.example.org/checkout'];
        yield 'port and query are kept' => ['http://localhost:8010///checkout?a=b//c', 'http://localhost:8010/checkout?a=b//c'];
        yield 'empty disables the custom checkout url' => ['', ''];
    }

    #[DataProvider('urls')]
    public function testDuplicateSlashesInThePathAreCollapsed(string $configured, string $expected): void
    {
        self::assertSame($expected, TopupService::normalizeCheckoutUrl($configured));
    }
}
