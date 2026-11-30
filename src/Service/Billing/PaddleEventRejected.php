<?php

declare(strict_types=1);

namespace App\Service\Billing;

/** Business validation failed – the event is stored with an error and not retried. */
final class PaddleEventRejected extends \RuntimeException
{
}
