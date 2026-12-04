<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Metadata only – prompt and completion contents are never stored.
 */
#[ORM\Entity]
#[ORM\Table(name: 'usage_record')]
#[ORM\Index(name: 'idx_usage_customer_created', columns: ['customer_id', 'created_at'])]
#[ORM\Index(name: 'idx_usage_model_created', columns: ['model', 'created_at'])]
#[ORM\Index(name: 'idx_usage_created', columns: ['created_at'])]
#[ORM\Index(name: 'idx_usage_ledger_entry', columns: ['ledger_entry_id'])] // ledger archive: find the record of a booking
class UsageRecord
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(type: Types::GUID)]
    public string $customerId;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $apiKeyId = null;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    public ?string $ledgerEntryId = null;

    #[ORM\Column(length: 100)]
    public string $model;

    #[ORM\Column(length: 100)]
    public string $upstreamModel;

    #[ORM\Column(length: 20)]
    public string $walletType;

    #[ORM\Column]
    public int $promptTokens = 0;

    #[ORM\Column]
    public int $completionTokens = 0;

    #[ORM\Column]
    public int $totalTokens = 0;

    #[ORM\Column]
    public bool $usageEstimated = false;

    #[ORM\Column(type: Types::BIGINT)]
    public int $cost = 0;

    #[ORM\Column(type: Types::BIGINT)]
    public int $upstreamCost = 0;

    /** @var array<string, string> */
    #[ORM\Column(type: Types::JSON)]
    public array $priceSnapshot = [];

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $upstreamRequestId = null;

    #[ORM\Column(length: 64)]
    public string $requestId;

    #[ORM\Column]
    public int $latencyMs = 0;

    #[ORM\Column(length: 30)]
    public string $status;

    #[ORM\Column]
    public bool $stream = false;

    #[ORM\Column(nullable: true)]
    public ?int $upstreamStatus = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    private function __construct()
    {
    }
}
