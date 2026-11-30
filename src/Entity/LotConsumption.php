<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'lot_consumption')]
#[ORM\Index(name: 'idx_lot_consumption_lot', columns: ['credit_lot_id'])]
class LotConsumption
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public LedgerEntry $ledgerEntry;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    public CreditLot $creditLot;

    /** Positive = consumed from the lot, negative = given back to the lot (e.g. chargeback reversal). */
    #[ORM\Column(type: Types::BIGINT)]
    public int $amount;

    private function __construct()
    {
    }
}
