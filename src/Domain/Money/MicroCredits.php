<?php

declare(strict_types=1);

namespace App\Domain\Money;

/**
 * Money is stored as integer micro-credits: 1 EUR = 1,000,000 µC. Never use floats.
 */
final class MicroCredits
{
    public const PER_UNIT = 1_000_000;

    /** Converts a decimal string ("25", "0.12") to micro-credits (half-up rounding). */
    public static function fromDecimal(string $amount): int
    {
        return (int) Decimal::roundHalfUp(bcmul(Decimal::normalize($amount), (string) self::PER_UNIT, 10));
    }

    /** Converts minor units (cents, as delivered by Paddle) to micro-credits. */
    public static function fromMinorUnits(string|int $cents): int
    {
        return (int) bcmul(Decimal::normalize((string) $cents), (string) (self::PER_UNIT / 100), 0);
    }

    /** Formats micro-credits as decimal string with 6 decimals, e.g. "24.999988". */
    public static function toDecimal(int $micro): string
    {
        return bcdiv((string) $micro, (string) self::PER_UNIT, 6);
    }
}
