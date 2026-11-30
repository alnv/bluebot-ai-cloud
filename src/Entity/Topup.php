<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'topup')]
#[ORM\UniqueConstraint(name: 'uniq_topup_paddle_txn', columns: ['paddle_transaction_id'])]
#[ORM\Index(name: 'idx_topup_customer_created', columns: ['customer_id', 'created_at'])]
class Topup
{
    public const PENDING = 'pending';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const REFUNDED = 'refunded';
    public const PARTIALLY_REFUNDED = 'partially_refunded';

    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Customer $customer;

    #[ORM\Column(length: 20)]
    public string $walletType;

    #[ORM\Column(length: 50)]
    public string $packageId;

    #[ORM\Column(type: Types::BIGINT)]
    public int $amount;

    #[ORM\Column(length: 64)]
    public string $priceId;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $paddleTransactionId = null;

    #[ORM\Column(length: 1000, nullable: true)]
    public ?string $checkoutUrl = null;

    #[ORM\Column(length: 20)]
    public string $status = self::PENDING;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    public int $refundedAmount = 0;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $creditLotId = null;

    #[ORM\Column]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $completedAt = null;

    public function __construct(Customer $customer, string $walletType, string $packageId, int $amount, string $priceId, \DateTimeImmutable $now)
    {
        $this->id = Uuid::v7()->toRfc4122();
        $this->customer = $customer;
        $this->walletType = $walletType;
        $this->packageId = $packageId;
        $this->amount = $amount;
        $this->priceId = $priceId;
        $this->createdAt = $now;
    }
}
