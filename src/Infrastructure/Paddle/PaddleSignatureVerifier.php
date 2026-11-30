<?php

declare(strict_types=1);

namespace App\Infrastructure\Paddle;

use Psr\Clock\ClockInterface;

/**
 * Verifies the "Paddle-Signature: ts=<unix>;h1=<hex>[;h1=<hex>]" header.
 * Signed payload = ts + ":" + raw body, HMAC-SHA256 with the notification destination's secret.
 * https://developer.paddle.com/webhooks/signature-verification.
 */
final class PaddleSignatureVerifier
{
    /** @param array{webhook_secret: string, webhook_tolerance_seconds: int} $paddleConfig */
    public function __construct(private readonly ClockInterface $clock, private readonly array $paddleConfig)
    {
    }

    public function verify(string $rawBody, ?string $header): bool
    {
        $secret = $this->paddleConfig['webhook_secret'];
        if ('' === $secret || null === $header || '' === $header) {
            return false;
        }
        $ts = null;
        $signatures = [];
        foreach (explode(';', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (2 !== \count($kv)) {
                continue;
            }
            if ('ts' === $kv[0]) {
                $ts = $kv[1];
            } elseif ('h1' === $kv[0]) {
                $signatures[] = strtolower($kv[1]);
            }
        }
        if (null === $ts || !ctype_digit($ts) || [] === $signatures) {
            return false;
        }
        if (abs($this->clock->now()->getTimestamp() - (int) $ts) > $this->paddleConfig['webhook_tolerance_seconds']) {
            return false;
        }
        $expected = hash_hmac('sha256', $ts.':'.$rawBody, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /** Helper for tests and local simulations. */
    public static function sign(string $rawBody, string $secret, int $ts): string
    {
        return \sprintf('ts=%d;h1=%s', $ts, hash_hmac('sha256', $ts.':'.$rawBody, $secret));
    }
}
