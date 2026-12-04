<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Monthly ledger archive: usage bookings older than the detail window are exported to a file, summarised in
 * ledger_summary and then deleted. The immutability triggers allow DELETE only for that job: the session
 * variable @ledger_archive_connection must hold the current connection id, the entry must be a usage booking
 * and its month must already be summarised. Everything else stays immutable.
 * Requires trigger privileges (like the initial migration). Adding the usage_record index is an online DDL on MySQL 8,
 * but takes a while on a large table.
 */
final class Version20261204110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ledger archive: ledger_summary, ledger_archive and guarded delete triggers for archived usage bookings.';
    }

    public function isTransactional(): bool
    {
        return false; // trigger DDL commits implicitly
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration requires MySQL.');

        $this->addSql('CREATE TABLE ledger_archive (period_start DATE NOT NULL, status VARCHAR(10) NOT NULL, file VARCHAR(255) DEFAULT NULL, sha256 VARCHAR(64) DEFAULT NULL, ledger_entries INT NOT NULL, lot_consumptions INT NOT NULL, usage_records INT NOT NULL, exported_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, file_deleted_at DATETIME DEFAULT NULL, PRIMARY KEY (period_start)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE ledger_summary (id CHAR(36) NOT NULL, period_start DATE NOT NULL, wallet_id CHAR(36) NOT NULL, customer_id CHAR(36) NOT NULL, model VARCHAR(100) NOT NULL, ledger_entries INT NOT NULL, amount BIGINT NOT NULL, balance_after BIGINT NOT NULL, prompt_tokens BIGINT NOT NULL, completion_tokens BIGINT NOT NULL, spend BIGINT NOT NULL, ovh_cost BIGINT NOT NULL, first_entry_at DATETIME NOT NULL, last_entry_at DATETIME NOT NULL, created_at DATETIME NOT NULL, INDEX idx_ledger_summary_wallet (wallet_id, period_start), INDEX idx_ledger_summary_customer (customer_id, period_start), UNIQUE INDEX uniq_ledger_summary (period_start, wallet_id, model), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        // Lets the archive job find the usage record of a booking (usage_record has no FK to ledger_entry).
        $this->addSql('CREATE INDEX idx_usage_ledger_entry ON usage_record (ledger_entry_id)');

        $this->addSql('DROP TRIGGER IF EXISTS ledger_entry_no_delete');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER ledger_entry_no_delete BEFORE DELETE ON ledger_entry FOR EACH ROW
            BEGIN
                IF NOT (
                    COALESCE(@ledger_archive_connection = CONNECTION_ID(), FALSE)
                    AND OLD.type = 'usage'
                    AND EXISTS (
                        SELECT 1 FROM ledger_archive a
                        WHERE a.period_start = DATE(DATE_FORMAT(OLD.created_at, '%Y-%m-01')) AND a.status IN ('exported', 'done')
                    )
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entry is immutable';
                END IF;
            END
            SQL);

        $this->addSql('DROP TRIGGER IF EXISTS lot_consumption_no_delete');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER lot_consumption_no_delete BEFORE DELETE ON lot_consumption FOR EACH ROW
            BEGIN
                IF NOT (
                    COALESCE(@ledger_archive_connection = CONNECTION_ID(), FALSE)
                    AND EXISTS (
                        SELECT 1 FROM ledger_entry l JOIN ledger_archive a ON a.period_start = DATE(DATE_FORMAT(l.created_at, '%Y-%m-01'))
                        WHERE l.id = OLD.ledger_entry_id AND l.type = 'usage' AND a.status IN ('exported', 'done')
                    )
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'lot_consumption is immutable';
                END IF;
            END
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER IF EXISTS ledger_entry_no_delete');
        $this->addSql("CREATE TRIGGER ledger_entry_no_delete BEFORE DELETE ON ledger_entry FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entry is immutable'");
        $this->addSql('DROP TRIGGER IF EXISTS lot_consumption_no_delete');
        $this->addSql("CREATE TRIGGER lot_consumption_no_delete BEFORE DELETE ON lot_consumption FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'lot_consumption is immutable'");
        $this->addSql('DROP INDEX idx_usage_ledger_entry ON usage_record');
        $this->addSql('DROP TABLE ledger_summary');
        $this->addSql('DROP TABLE ledger_archive');
    }
}
