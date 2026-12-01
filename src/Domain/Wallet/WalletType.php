<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

enum WalletType: string
{
    case Prosearch = 'prosearch';

    public static function fromIdentifier(string $identifier): ?self
    {
        return match ($identifier) {
            self::Prosearch->value, 'text', 'embedding' => self::Prosearch,
            default => null,
        };
    }
}
