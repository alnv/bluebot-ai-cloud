<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Run in maintenance mode: stop wallet writers (HTTP, including webhooks, workers and scheduled jobs),
 * drain in-flight requests holding wallet IDs, and take a backup. Resume only on the canonical-wallet code.
 * Held reservations left by crashed requests retain their IDs and can be released by normal orphan cleanup.
 * Run via Doctrine with trigger and routine privileges; do not run two migration sessions concurrently.
 */
final class Version20261201095441 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Merge text/embedding wallets into prosearch; retain historical ledger snapshots and billing links.';
    }

    public function isTransactional(): bool
    {
        // MySQL trigger/routine DDL implicitly commits; the procedure wraps all data changes in one transaction.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'This migration requires MySQL.');

        $this->addSql('DROP PROCEDURE IF EXISTS merge_prosearch_wallets');
        $this->addSql(<<<'SQL'
            CREATE PROCEDURE merge_prosearch_wallets(IN verify_only BOOLEAN) SQL SECURITY INVOKER
            BEGIN
                DECLARE failure_message VARCHAR(128);
                IF verify_only THEN
                    IF @prosearch_merge_error IS NOT NULL THEN
                        SET failure_message = LEFT(@prosearch_merge_error, 128);
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = failure_message;
                    END IF;
                ELSE
                    BEGIN
                        DECLARE done BOOLEAN DEFAULT FALSE;
                        DECLARE customer, target, text_id, embedding_id, prosearch_id, last_topup_id, marker_id, lot_id CHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
                        DECLARE last_topup, first_created DATETIME;
                        DECLARE pooled_balance, pooled_reserved, threshold_baseline, lot_remaining, consumed BIGINT;
                        DECLARE debt_to_cover DECIMAL(21,0);
                        DECLARE millis CHAR(12);
                        DECLARE pools CURSOR FOR
                            SELECT customer_id,
                                   MAX(CASE WHEN type = 'text' THEN id END),
                                   MAX(CASE WHEN type = 'embedding' THEN id END),
                                   MAX(CASE WHEN type = 'prosearch' THEN id END),
                                   SUM(balance), SUM(reserved), MIN(created_at), MAX(last_topup_at),
                                   SUM(CASE WHEN balance < 0 THEN -CAST(balance AS DECIMAL(20,0)) ELSE 0 END)
                            FROM wallet
                            WHERE type IN ('text', 'embedding', 'prosearch')
                            GROUP BY customer_id
                            HAVING COUNT(*) > 1;
                        DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = TRUE;
                        DECLARE EXIT HANDLER FOR SQLEXCEPTION
                        BEGIN
                            GET DIAGNOSTICS CONDITION 1 @prosearch_merge_error = MESSAGE_TEXT;
                            ROLLBACK;
                            SET @prosearch_merge_connection = NULL;
                        END;

                        SET @prosearch_merge_error = NULL;
                        START TRANSACTION;
                        SET @prosearch_merge_connection = CONNECTION_ID();
                        OPEN pools;
                        read_pools: LOOP
                            FETCH pools INTO customer, text_id, embedding_id, prosearch_id, pooled_balance,
                                             pooled_reserved, first_created, last_topup, debt_to_cover;
                            IF done THEN LEAVE read_pools; END IF;
                            SET target = COALESCE(prosearch_id, text_id, embedding_id);

                            -- Keeping child IDs also keeps refund/topup, usage and historical lot-consumption links intact.
                            UPDATE credit_lot SET wallet_id = target WHERE wallet_id IN (text_id, embedding_id, prosearch_id) AND wallet_id <> target;
                            UPDATE reservation SET wallet_id = target WHERE wallet_id IN (text_id, embedding_id, prosearch_id) AND wallet_id <> target;
                            UPDATE ledger_entry SET wallet_id = target WHERE wallet_id IN (text_id, embedding_id, prosearch_id) AND wallet_id <> target;

                            -- Find the combined balance just after the most recent topup, not the sum of stale per-wallet baselines.
                            SET threshold_baseline = 0;
                            IF last_topup IS NOT NULL THEN
                                SET last_topup_id = COALESCE((
                                    SELECT MAX(id) FROM ledger_entry WHERE wallet_id = target AND type = 'topup' AND created_at = last_topup
                                ), '');
                                SET threshold_baseline = pooled_balance - (
                                    SELECT COALESCE(SUM(amount), 0) FROM ledger_entry WHERE wallet_id = target
                                    AND (created_at > last_topup OR (created_at = last_topup AND id > last_topup_id))
                                );
                            END IF;

                            -- Keep the original balance_after values: they are snapshots of the old individual wallets.
                            -- Append a zero-value boundary with the shared opening balance and original wallet IDs.
                            -- Use a UUIDv7-shaped ID so the marker sorts with the application's time-ordered ledger IDs.
                            SET millis = LPAD(HEX(FLOOR(UNIX_TIMESTAMP(NOW(3)) * 1000)), 12, '0');
                            SET marker_id = LOWER(CONCAT(LEFT(millis, 8), '-', RIGHT(millis, 4), '-7000-8000-', LEFT(REPLACE(UUID(), '-', ''), 12)));
                            INSERT INTO ledger_entry (id, wallet_id, type, amount, balance_after, reference_type, reference_id, metadata, created_at)
                            VALUES (marker_id, target, 'adjustment', 0, pooled_balance, 'wallet_merge', customer,
                                    JSON_OBJECT('legacy_balance_after_is_wallet_local', TRUE, 'text_wallet_id', text_id,
                                                'embedding_wallet_id', embedding_id, 'prosearch_wallet_id', prosearch_id), UTC_TIMESTAMP());

                            -- Debt and spendable lots must not coexist in a wallet. Net pre-existing debt against the
                            -- other wallets' live lots in application FIFO order; audit the allocations on the boundary.
                            cover_debt: WHILE debt_to_cover > 0 DO
                                SET lot_id = (
                                    SELECT id FROM credit_lot WHERE wallet_id = target AND expired_at IS NULL AND remaining_amount > 0
                                    ORDER BY expires_at, id LIMIT 1
                                );
                                IF lot_id IS NULL THEN LEAVE cover_debt; END IF;
                                SET lot_remaining = (SELECT remaining_amount FROM credit_lot WHERE id = lot_id);
                                SET consumed = LEAST(debt_to_cover, lot_remaining);
                                UPDATE credit_lot SET remaining_amount = remaining_amount - consumed WHERE id = lot_id;
                                INSERT INTO lot_consumption (id, ledger_entry_id, credit_lot_id, amount) VALUES (UUID(), marker_id, lot_id, consumed);
                                SET debt_to_cover = debt_to_cover - consumed;
                            END WHILE;

                            DELETE FROM wallet WHERE id IN (text_id, embedding_id, prosearch_id) AND id <> target;
                            UPDATE wallet SET type = 'prosearch', balance = pooled_balance, reserved = pooled_reserved,
                                              balance_after_last_topup = threshold_baseline, last_topup_at = last_topup,
                                              threshold_notified_at = NULL, zero_notified_at = NULL, created_at = first_created
                            WHERE id = target;
                        END LOOP;
                        CLOSE pools;

                        -- Single legacy wallets retain their IDs, history and notification state without a merge entry.
                        UPDATE wallet SET type = 'prosearch' WHERE type IN ('text', 'embedding');
                        SET @prosearch_merge_connection = NULL;
                        COMMIT;
                    END;
                END IF;
            END
            SQL);

        // Install the alternate guard before dropping the original. It only permits this connection to
        // reparent a legacy entry to another wallet belonging to the same customer without other edits.
        // For an interrupted deployment, keep writers stopped and rerun; the pool transaction is replay-safe.
        $this->addSql('DROP TRIGGER IF EXISTS ledger_entry_prosearch_merge_guard');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER ledger_entry_prosearch_merge_guard BEFORE UPDATE ON ledger_entry FOR EACH ROW
            BEGIN
                IF NOT (
                    COALESCE(@prosearch_merge_connection = CONNECTION_ID(), FALSE)
                    AND NOT (NEW.wallet_id <=> OLD.wallet_id)
                    AND BINARY NEW.id <=> BINARY OLD.id
                    AND BINARY NEW.type <=> BINARY OLD.type
                    AND NEW.amount <=> OLD.amount
                    AND NEW.balance_after <=> OLD.balance_after
                    AND BINARY NEW.reference_type <=> BINARY OLD.reference_type
                    AND BINARY NEW.reference_id <=> BINARY OLD.reference_id
                    AND BINARY NEW.metadata <=> BINARY OLD.metadata
                    AND NEW.created_at <=> OLD.created_at
                    AND EXISTS (
                        SELECT 1 FROM wallet source JOIN wallet destination ON destination.customer_id = source.customer_id
                        WHERE source.id = OLD.wallet_id AND source.type IN ('text', 'embedding')
                          AND destination.id = NEW.wallet_id AND destination.type IN ('text', 'embedding', 'prosearch')
                    )
                ) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entry is immutable';
                END IF;
            END
            SQL);
        $this->addSql('DROP TRIGGER IF EXISTS ledger_entry_no_update');
        $this->addSql('CALL merge_prosearch_wallets(FALSE)');
        $this->addSql("CREATE TRIGGER ledger_entry_no_update BEFORE UPDATE ON ledger_entry FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ledger_entry is immutable'");
        $this->addSql('DROP TRIGGER ledger_entry_prosearch_merge_guard');
        // A data failure rolls back first, restores the original trigger, and then fails the migration.
        $this->addSql('CALL merge_prosearch_wallets(TRUE)');
        $this->addSql('DROP PROCEDURE merge_prosearch_wallets');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Shared wallet activity cannot be split back into the original wallets; restore the pre-migration backup instead.');
    }
}
