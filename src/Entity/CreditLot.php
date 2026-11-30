<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'credit_lot')]
#[ORM\Index(name: 'idx_lot_wallet_expiry', columns: ['wallet_id', 'remaining_amount', 'expires_at'])]
#[ORM\Index(name: 'idx_lot_expiry', columns: ['expires_at', 'remaining_amount'])]
#[ORM\Index(name: 'idx_lot_topup', columns: ['topup_id'])]
class CreditLot
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Wallet $wallet;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $topupId = null;

    #[ORM\Column(length: 20)]
    public string $source; // topup | adjustment

    #[ORM\Column(type: Types::BIGINT)]
    public int $originalAmount;

    #[ORM\Column(type: Types::BIGINT)]
    public int $remainingAmount;

    #[ORM\Column]
    public \DateTimeImmutable $purchasedAt;

    #[ORM\Column]
    public \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $expiredAt = null;

    /** @var list<int> */
    #[ORM\Column(type: Types::JSON)]
    public array $remindersSent = [];

    private function __construct()
    {
    }
}
