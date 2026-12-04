<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Monthly sum of archived usage bookings per wallet and model (written by LedgerArchiver, kept forever).
 * The id is the id of the newest archived booking it contains (UUIDv7), so it sorts between the remaining ledger entries.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'ledger_summary')]
#[ORM\UniqueConstraint(name: 'uniq_ledger_summary', columns: ['period_start', 'wallet_id', 'model'])]
#[ORM\Index(name: 'idx_ledger_summary_wallet', columns: ['wallet_id', 'period_start'])]
#[ORM\Index(name: 'idx_ledger_summary_customer', columns: ['customer_id', 'period_start'])]
class LedgerSummary
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $periodStart;

    #[ORM\Column(type: Types::GUID)]
    public string $walletId;

    #[ORM\Column(type: Types::GUID)]
    public string $customerId;

    #[ORM\Column(length: 100)]
    public string $model;

    #[ORM\Column(type: Types::INTEGER)]
    public int $ledgerEntries;

    /** Sum of the ledger amounts (negative). */
    #[ORM\Column(type: Types::BIGINT)]
    public int $amount;

    /** balance_after of the last booking of this model in the month. */
    #[ORM\Column(type: Types::BIGINT)]
    public int $balanceAfter;

    #[ORM\Column(type: Types::BIGINT)]
    public int $promptTokens;

    #[ORM\Column(type: Types::BIGINT)]
    public int $completionTokens;

    /** Sell price (usage_record.cost). */
    #[ORM\Column(type: Types::BIGINT)]
    public int $spend;

    /** Purchase price at OVH (usage_record.upstream_cost). */
    #[ORM\Column(type: Types::BIGINT)]
    public int $ovhCost;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $firstEntryAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $lastEntryAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    private function __construct()
    {
    }
}
