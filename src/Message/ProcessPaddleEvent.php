<?php

declare(strict_types=1);

namespace App\Message;

final class ProcessPaddleEvent implements AsyncMessageInterface
{
    public function __construct(public string $eventId)
    {
    }
}
