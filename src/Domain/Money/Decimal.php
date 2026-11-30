<?php

declare(strict_types=1);

namespace App\Domain\Money;

/**
 * BCMath helpers for decimal strings.
 */
final class Decimal
{
    public const SCALE = 10;

    /** @return numeric-string */
    public static function normalize(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a valid decimal number.', $value));
        }
        \assert(is_numeric($value));

        return $value;
    }

    /** Rounds a decimal string half-up (away from zero for .5) to an integer string. */
    public static function roundHalfUp(string $value): string
    {
        $value = self::normalize($value);
        $negative = str_starts_with($value, '-');
        /** @var numeric-string $abs */
        $abs = $negative ? substr($value, 1) : $value;
        $rounded = bcadd($abs, '0.5', 0); // bcadd truncates → floor(abs + 0.5)
        if ('0' === $rounded) {
            return '0';
        }

        return $negative ? '-'.$rounded : $rounded;
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function add(string $a, string $b): string
    {
        return bcadd(self::normalize($a), self::normalize($b), self::SCALE);
    }

    /** Strips trailing zeros: "0.1200000000" → "0.12". */
    public static function trim(string $value): string
    {
        if (!str_contains($value, '.')) {
            return $value;
        }
        $value = rtrim(rtrim($value, '0'), '.');

        return '' === $value || '-0' === $value ? '0' : $value;
    }
}
