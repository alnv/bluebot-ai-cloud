<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Wallet\WalletType;
use PHPUnit\Framework\TestCase;

final class WalletTypeTest extends TestCase
{
    public function testOnlyProsearchIsACanonicalWalletType(): void
    {
        self::assertSame(['prosearch'], array_column(WalletType::cases(), 'value'));
    }

    public function testLegacyIdentifiersResolveToTheCanonicalWallet(): void
    {
        foreach (['prosearch', 'text', 'embedding'] as $identifier) {
            self::assertSame(WalletType::Prosearch, WalletType::fromIdentifier($identifier));
        }
        self::assertNull(WalletType::fromIdentifier('unknown'));
    }
}
