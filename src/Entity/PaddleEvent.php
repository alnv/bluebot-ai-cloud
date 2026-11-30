<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'paddle_event')]
class PaddleEvent
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public string $eventId;

    #[ORM\Column(length: 64)]
    public string $eventType;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $occurredAt = null;

    #[ORM\Column(type: Types::TEXT)]
    public string $payload;

    #[ORM\Column]
    public \DateTimeImmutable $receivedAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(length: 1000, nullable: true)]
    public ?string $error = null;

    private function __construct()
    {
    }
}
