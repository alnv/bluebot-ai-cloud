<?php

declare(strict_types=1);

namespace App\Message;

final class CheckWalletThreshold implements AsyncMessageInterface
{
    public function __construct(public string $walletId)
    {
    }
}
