<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Balance fields are only modified by App\Service\Wallet\WalletService (atomic DBAL statements).
 */
#[ORM\Entity]
#[ORM\Table(name: 'wallet')]
#[ORM\UniqueConstraint(name: 'uniq_wallet_customer_type', columns: ['customer_id', 'type'])]
class Wallet
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Customer $customer;

    #[ORM\Column(length: 20)]
    public string $type;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $balance = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $reserved = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $balanceAfterLastTopup = 0;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastTopupAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $thresholdNotifiedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $zeroNotifiedAt = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    public function __construct(Customer $customer, string $type, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->customer = $customer;
        $this->type = $type;
        $this->createdAt = $now;
    }
}
