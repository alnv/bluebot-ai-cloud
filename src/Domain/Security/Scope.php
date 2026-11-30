<?php

declare(strict_types=1);

namespace App\Domain\Security;

enum Scope: string
{
    case InferenceText = 'inference:text';
    case InferenceEmbedding = 'inference:embedding';
    case BillingRead = 'billing:read';
    case BillingWrite = 'billing:write';
    case KeysManage = 'keys:manage';

    /** @return list<string> */
    public static function all(): array
    {
        return array_map(static fn (self $s): string => $s->value, self::cases());
    }
}
