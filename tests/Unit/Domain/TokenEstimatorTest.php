<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Domain\Pricing\TokenEstimator;
use PHPUnit\Framework\TestCase;

final class TokenEstimatorTest extends TestCase
{
    public function testTextEstimateIsConservative(): void
    {
        $e = new TokenEstimator(3);
        self::assertSame(4, $e->estimateText('Hello world')); // 11 chars / 3 → ceil 3.67
        self::assertSame(1, $e->estimateText('äöü'));       // multibyte counts as characters
        self::assertSame(0, $e->estimateText(''));
    }

    public function testChatEstimateIncludesMessagesToolsAndOverhead(): void
    {
        $e = new TokenEstimator(3);
        $base = $e->estimateChatPrompt(['messages' => [['role' => 'user', 'content' => 'abcdef']]]);
        self::assertGreaterThan(2, $base);
        $withTools = $e->estimateChatPrompt(['messages' => [['role' => 'user', 'content' => 'abcdef']], 'tools' => [['type' => 'function', 'function' => ['name' => 'get_weather', 'parameters' => ['type' => 'object']]]]]);
        self::assertGreaterThan($base, $withTools);
        // multimodal content arrays are flattened
        self::assertGreaterThan(8, $e->estimateChatPrompt(['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => str_repeat('x', 30)]]]]]));
    }

    public function testEmbeddingInputVariants(): void
    {
        $e = new TokenEstimator(3);
        self::assertSame(2, $e->estimateEmbeddingInput('abc'));
        self::assertSame(4, $e->estimateEmbeddingInput(['abc', 'def']));
        self::assertSame(3, $e->estimateEmbeddingInput([1, 2, 3]));
        self::assertSame(5, $e->estimateEmbeddingInput([[1, 2], [3, 4, 5]]));
        self::assertSame(0, $e->estimateEmbeddingInput(null));
    }
}
