<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One row per archived month (LedgerArchiver). exported: file + summaries written, bookings being deleted; done: deleted.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ledger_archive')]
class LedgerArchive
{
    public const EXPORTED = 'exported';
    public const DONE = 'done';

    #[ORM\Id]
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $periodStart;

    #[ORM\Column(length: 10)]
    public string $status;

    /** File name inside LEDGER_ARCHIVE_DIR; null if the month had no bookings. */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $file = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $sha256 = null;

    #[ORM\Column(type: Types::INTEGER)]
    public int $ledgerEntries = 0;

    #[ORM\Column(type: Types::INTEGER)]
    public int $lotConsumptions = 0;

    #[ORM\Column(type: Types::INTEGER)]
    public int $usageRecords = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $exportedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $completedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $fileDeletedAt = null;

    private function __construct()
    {
    }
}
