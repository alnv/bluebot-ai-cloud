<?php

declare(strict_types=1);

namespace App\Service\Inference;

/** @internal */
final class StreamState
{
    /** @var array{prompt_tokens: int, completion_tokens: int}|null */
    public ?array $usage = null;
    public int $completionChars = 0;
    public ?string $upstreamId = null;
}
