<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'reservation')]
#[ORM\Index(name: 'idx_reservation_status_expires', columns: ['status', 'expires_at'])]
#[ORM\Index(name: 'idx_reservation_wallet', columns: ['wallet_id', 'status'])]
class Reservation
{
    public const HELD = 'held';
    public const SETTLED = 'settled';
    public const RELEASED = 'released';

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Wallet $wallet;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $apiKeyId = null;

    #[ORM\Column(type: Types::BIGINT)]
    public int $amount;

    #[ORM\Column(length: 10)]
    public string $status;

    #[ORM\Column(length: 64)]
    public string $requestId;

    #[ORM\Column]
    public \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $closedAt = null;

    private function __construct()
    {
    }
}
