<?php

declare(strict_types=1);

namespace App\Infrastructure\Ovh;

final class UpstreamUnavailableException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $timeout = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
