<?php

declare(strict_types=1);

namespace App\Infrastructure\Paddle;

final class PaddleApiException extends \RuntimeException
{
    /** @param array<string, mixed> $error */
    public function __construct(string $message, public readonly int $status = 0, public readonly array $error = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function paddleCode(): ?string
    {
        return isset($this->error['code']) ? (string) $this->error['code'] : null;
    }
}
