<?php

declare(strict_types=1);

namespace App\Tests\Unit\Paddle;

use App\Infrastructure\Paddle\PaddleSignatureVerifier;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class PaddleSignatureVerifierTest extends TestCase
{
    private const SECRET = 'pdl_ntfset_01abc_secret';
    private const BODY = '{"event_id":"evt_1","event_type":"transaction.completed","data":{}}';

    private function verifier(int $now, int $tolerance = 300, string $secret = self::SECRET): PaddleSignatureVerifier
    {
        return new PaddleSignatureVerifier(new MockClock('@'.$now), ['webhook_secret' => $secret, 'webhook_tolerance_seconds' => $tolerance]);
    }

    public function testValidSignature(): void
    {
        $ts = 1_700_000_000;
        self::assertTrue($this->verifier($ts + 10)->verify(self::BODY, PaddleSignatureVerifier::sign(self::BODY, self::SECRET, $ts)));
    }

    public function testMatchesDocumentedFormatManually(): void
    {
        $ts = 1_671_552_777;
        $h1 = hash_hmac('sha256', $ts.':'.self::BODY, self::SECRET);
        self::assertTrue($this->verifier($ts)->verify(self::BODY, "ts=$ts;h1=$h1"));
    }

    public function testTamperedBodyIsRejected(): void
    {
        $ts = 1_700_000_000;
        $header = PaddleSignatureVerifier::sign(self::BODY, self::SECRET, $ts);
        self::assertFalse($this->verifier($ts)->verify(str_replace('evt_1', 'evt_2', self::BODY), $header));
    }

    public function testWrongSecretIsRejected(): void
    {
        $ts = 1_700_000_000;
        self::assertFalse($this->verifier($ts)->verify(self::BODY, PaddleSignatureVerifier::sign(self::BODY, 'other', $ts)));
    }

    public function testReplayOutsideToleranceIsRejected(): void
    {
        $ts = 1_700_000_000;
        $header = PaddleSignatureVerifier::sign(self::BODY, self::SECRET, $ts);
        self::assertFalse($this->verifier($ts + 301)->verify(self::BODY, $header));
        self::assertFalse($this->verifier($ts - 301)->verify(self::BODY, $header));
        self::assertTrue($this->verifier($ts + 300)->verify(self::BODY, $header));
    }

    public function testAnyOfMultipleH1SignaturesMayMatch(): void
    {
        $ts = 1_700_000_000;
        $valid = hash_hmac('sha256', $ts.':'.self::BODY, self::SECRET);
        self::assertTrue($this->verifier($ts)->verify(self::BODY, "ts=$ts;h1=deadbeef;h1=$valid"));
    }

    public function testMalformedHeadersAreRejected(): void
    {
        $v = $this->verifier(1_700_000_000);
        self::assertFalse($v->verify(self::BODY, null));
        self::assertFalse($v->verify(self::BODY, ''));
        self::assertFalse($v->verify(self::BODY, 'h1=abc'));
        self::assertFalse($v->verify(self::BODY, 'ts=abc;h1=abc'));
        self::assertFalse($this->verifier(1_700_000_000, 300, '')->verify(self::BODY, PaddleSignatureVerifier::sign(self::BODY, '', 1_700_000_000)), 'empty secret never verifies');
    }
}
