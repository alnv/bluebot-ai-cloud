<?php

declare(strict_types=1);

namespace App\Domain\Wallet;

enum WalletType: string
{
    case Text = 'text';
    case Embedding = 'embedding';

    public function scope(): string
    {
        return match ($this) {
            self::Text => 'inference:text',
            self::Embedding => 'inference:embedding',
        };
    }
}
