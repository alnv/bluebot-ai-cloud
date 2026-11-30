<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Logging\RequestIdProcessor;
use App\Security\ApiKeyGenerator;
use App\Security\SecretBox;
use PHPUnit\Framework\TestCase;

final class ApiKeyAndLoggingTest extends TestCase
{
    public function testGeneratedKeyFormatAndHash(): void
    {
        $key = (new ApiKeyGenerator())->generate();
        self::assertMatchesRegularExpression('/^sk_live_[0-9A-Za-z]{40}$/', $key['plain']);
        self::assertSame(hash('sha256', $key['plain']), $key['hash']);
        self::assertSame(substr($key['plain'], 8, 8), $key['prefix']);
        self::assertNotSame($key['plain'], (new ApiKeyGenerator())->generate()['plain']);
    }

    public function testSecretsAreScrubbedFromLogs(): void
    {
        $line = RequestIdProcessor::scrub('Authorization: Bearer sk_live_abcdefghijklmnop and key sk_live_ZYXWVUTSRQ token pdl_ntfset_0123456789abc');
        self::assertStringNotContainsString('abcdefghijklmnop', $line);
        self::assertStringNotContainsString('ZYXWVUTSRQ', $line);
        self::assertStringNotContainsString('0123456789abc', $line);
    }

    public function testSecretBoxRoundTrip(): void
    {
        $box = new SecretBox(base64_encode(random_bytes(32)));
        $cipher = $box->encrypt('whsec_123');
        self::assertNotSame('whsec_123', $cipher);
        self::assertSame('whsec_123', $box->decrypt($cipher));
    }
}
