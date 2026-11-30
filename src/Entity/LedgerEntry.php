<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Immutable: a DB trigger rejects UPDATE/DELETE (see migration).
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ledger_entry')]
#[ORM\Index(name: 'idx_ledger_wallet_created', columns: ['wallet_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_ledger_reference', columns: ['reference_type', 'reference_id'])]
class LedgerEntry
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public Wallet $wallet;

    #[ORM\Column(length: 30)]
    public string $type;

    #[ORM\Column(type: Types::BIGINT)]
    public int $amount;

    #[ORM\Column(type: Types::BIGINT)]
    public int $balanceAfter;

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $referenceType = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $referenceId = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSON)]
    public array $metadata = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    private function __construct()
    {
    }
}
