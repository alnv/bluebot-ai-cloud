<?php

declare(strict_types=1);

namespace App\Domain\Pricing;

use App\Domain\Security\Scope;

enum InferenceType: string
{
    case Text = 'text';
    case Embedding = 'embedding';

    public function scope(): string
    {
        return match ($this) {
            self::Text => Scope::InferenceText->value,
            self::Embedding => Scope::InferenceEmbedding->value,
        };
    }
}
