<?php

declare(strict_types=1);

namespace App\Security;

/**
 * API keys: "sk_live_" + 40 base62 chars (~238 bit). Only the SHA-256 hash and the first 8 characters of the random part are stored.
 */
final class ApiKeyGenerator
{
    public const KEY_PREFIX = 'sk_live_';
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** @return array{plain: string, hash: string, prefix: string} */
    public function generate(): array
    {
        $random = self::randomString(40);
        $plain = self::KEY_PREFIX.$random;

        return ['plain' => $plain, 'hash' => self::hash($plain), 'prefix' => substr($random, 0, 8)];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function randomString(int $length): string
    {
        $out = '';
        $max = \strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; ++$i) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }

    /** Random URL-safe token for e-mail links. */
    public static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
