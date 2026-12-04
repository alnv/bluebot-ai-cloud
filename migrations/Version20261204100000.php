<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Storage optimisation (PLAN-DB-OPTIMIERUNG.md, steps 3 and 4). Both changes rebuild tables: take a backup first and run
 * it in a maintenance window, or with pt-online-schema-change / gh-ost on large tables. No data changes.
 */
final class Version20261204100000 extends AbstractMigration
{
    /** Single-column FK indexes covered by a composite index with the same leading column. */
    private const REDUNDANT_INDEXES = [
        'ledger_entry' => ['IDX_64272A69712520F3', 'wallet_id', 'idx_ledger_wallet_created'],
        'credit_lot' => ['IDX_A4FA0D1F712520F3', 'wallet_id', 'idx_lot_wallet_expiry'],
        'reservation' => ['IDX_42C84955712520F3', 'wallet_id', 'idx_reservation_wallet'],
        'topup' => ['IDX_FF89C2989395C3F3', 'customer_id', 'idx_topup_customer_created'],
        'wallet' => ['IDX_7C68921F9395C3F3', 'customer_id', 'uniq_wallet_customer_type'],
    ];

    public function getDescription(): string
    {
        return 'Compress usage_record (ROW_FORMAT=COMPRESSED) and drop redundant foreign-key indexes.';
    }

    public function isTransactional(): bool
    {
        return false; // DDL commits implicitly in MySQL
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration requires MySQL.');

        // Step 3: compressed rows need file-per-table tablespaces (default since MySQL 5.6; on 5.7 also Barracuda).
        $filePerTable = (int) $this->connection->fetchOne('SELECT @@innodb_file_per_table');
        $this->warnIf(1 !== $filePerTable, 'innodb_file_per_table is off: usage_record stays uncompressed.');
        if (1 === $filePerTable) {
            $this->addSql('ALTER TABLE usage_record ROW_FORMAT=COMPRESSED KEY_BLOCK_SIZE=8');
        }

        // Step 4: the composite index serves the foreign key, so the single-column one can go.
        foreach (self::REDUNDANT_INDEXES as $table => [$index, $column, $coveredBy]) {
            $exists = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                [$table, $index],
            );
            $leading = $this->connection->fetchOne(
                'SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? AND seq_in_index = 1',
                [$table, $coveredBy],
            );
            $this->abortIf(\is_string($leading) && $leading !== $column, \sprintf('%s.%s does not start with %s.', $table, $coveredBy, $column));
            if ($exists > 0 && $column === $leading) {
                $this->addSql(\sprintf('DROP INDEX %s ON %s', $index, $table));
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::REDUNDANT_INDEXES as $table => [$index, $column]) {
            $this->addSql(\sprintf('CREATE INDEX %s ON %s (%s)', $index, $table, $column));
        }
        $this->addSql('ALTER TABLE usage_record ROW_FORMAT=DYNAMIC KEY_BLOCK_SIZE=0');
    }
}
