<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

/**
 * Conservative token estimates (used for reservations and as fallback when upstream usage is missing).
 */
final class TokenEstimator
{
    private const PER_MESSAGE_OVERHEAD = 8;

    public function __construct(private readonly int $charsPerToken = 3)
    {
        if ($charsPerToken < 1) {
            throw new \InvalidArgumentException('charsPerToken must be >= 1.');
        }
    }

    public function estimateText(string $text): int
    {
        return $this->tokensForChars(mb_strlen($text, 'UTF-8'));
    }

    public function tokensForChars(int $chars): int
    {
        return (int) ceil(max(0, $chars) / $this->charsPerToken);
    }

    /**
     * Chat request: counts message contents plus tool/function definitions and a per-message overhead.
     *
     * @param array<string, mixed> $payload
     */
    public function estimateChatPrompt(array $payload): int
    {
        $tokens = 0;
        $messages = \is_array($payload['messages'] ?? null) ? $payload['messages'] : [];
        foreach ($messages as $message) {
            $tokens += self::PER_MESSAGE_OVERHEAD;
            if (!\is_array($message)) {
                continue;
            }
            $tokens += $this->estimateText($this->flatten($message));
        }
        foreach (['tools', 'functions', 'response_format'] as $key) {
            if (isset($payload[$key])) {
                $tokens += $this->estimateText((string) json_encode($payload[$key]));
            }
        }

        return $tokens + self::PER_MESSAGE_OVERHEAD;
    }

    /**
     * Embedding input: string | list<string> | list<int> (token ids) | list<list<int>>.
     */
    public function estimateEmbeddingInput(mixed $input): int
    {
        if (\is_string($input)) {
            return $this->estimateText($input) + 1;
        }
        if (!\is_array($input)) {
            return 0;
        }
        $tokens = 0;
        foreach ($input as $item) {
            if (\is_int($item)) {
                ++$tokens; // token id
            } elseif (\is_array($item)) {
                $tokens += \count($item);
            } elseif (\is_string($item)) {
                $tokens += $this->estimateText($item) + 1;
            }
        }

        return $tokens;
    }

    /** @param array<mixed> $value */
    private function flatten(array $value): string
    {
        $out = '';
        array_walk_recursive($value, static function (mixed $v) use (&$out): void {
            if (\is_string($v)) {
                $out .= $v.' ';
            } elseif (\is_scalar($v)) {
                $out .= $v.' ';
            }
        });

        return $out;
    }
}
