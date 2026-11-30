<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125110143 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Initial schema: customers, keys, wallets, credit lots, immutable ledger, reservations, usage, top-ups, Paddle events.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_key (id CHAR(36) NOT NULL, name VARCHAR(100) NOT NULL, prefix VARCHAR(16) NOT NULL, key_hash VARCHAR(64) NOT NULL, scopes JSON NOT NULL, expires_at DATETIME DEFAULT NULL, last_used_at DATETIME DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, customer_id CHAR(36) NOT NULL, INDEX idx_api_key_customer (customer_id), UNIQUE INDEX uniq_api_key_hash (key_hash), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE credit_lot (id CHAR(36) NOT NULL, topup_id CHAR(36) DEFAULT NULL, source VARCHAR(20) NOT NULL, original_amount BIGINT NOT NULL, remaining_amount BIGINT NOT NULL, purchased_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, expired_at DATETIME DEFAULT NULL, reminders_sent JSON NOT NULL, wallet_id CHAR(36) NOT NULL, INDEX idx_lot_wallet_expiry (wallet_id, remaining_amount, expires_at), INDEX idx_lot_expiry (expires_at, remaining_amount), INDEX idx_lot_topup (topup_id), INDEX IDX_A4FA0D1F712520F3 (wallet_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE customer (id CHAR(36) NOT NULL, email VARCHAR(254) NOT NULL, status VARCHAR(20) NOT NULL, customer_type VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, company_name VARCHAR(200) DEFAULT NULL, vat_id VARCHAR(32) DEFAULT NULL, billing_address JSON DEFAULT NULL, paddle_customer_id VARCHAR(64) DEFAULT NULL, paddle_business_id VARCHAR(64) DEFAULT NULL, paddle_address_id VARCHAR(64) DEFAULT NULL, terms_version VARCHAR(20) NOT NULL, terms_accepted_at DATETIME NOT NULL, privacy_version VARCHAR(20) NOT NULL, privacy_accepted_at DATETIME NOT NULL, notification_threshold_percent SMALLINT NOT NULL, notify_on_zero TINYINT NOT NULL, notification_email VARCHAR(254) DEFAULT NULL, webhook_url VARCHAR(500) DEFAULT NULL, webhook_secret_encrypted LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, verified_at DATETIME DEFAULT NULL, suspended_at DATETIME DEFAULT NULL, suspended_reason VARCHAR(500) DEFAULT NULL, deleted_at DATETIME DEFAULT NULL, INDEX idx_customer_status_created (status, created_at), UNIQUE INDEX uniq_customer_email (email), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE idempotency_record (id CHAR(36) NOT NULL, scope VARCHAR(64) NOT NULL, idempotency_key VARCHAR(255) NOT NULL, request_hash VARCHAR(64) NOT NULL, response_status INT DEFAULT NULL, response_body LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_idempotency_created (created_at), UNIQUE INDEX uniq_idempotency_scope_key (scope, idempotency_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE ledger_entry (id CHAR(36) NOT NULL, type VARCHAR(30) NOT NULL, amount BIGINT NOT NULL, balance_after BIGINT NOT NULL, reference_type VARCHAR(30) DEFAULT NULL, reference_id VARCHAR(100) DEFAULT NULL, metadata JSON NOT NULL, created_at DATETIME NOT NULL, wallet_id CHAR(36) NOT NULL, INDEX idx_ledger_wallet_created (wallet_id, created_at, id), INDEX idx_ledger_reference (reference_type, reference_id), INDEX IDX_64272A69712520F3 (wallet_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE lot_consumption (id CHAR(36) NOT NULL, amount BIGINT NOT NULL, ledger_entry_id CHAR(36) NOT NULL, credit_lot_id CHAR(36) NOT NULL, INDEX idx_lot_consumption_lot (credit_lot_id), INDEX IDX_798B9B45EB264CB8 (ledger_entry_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE notification_log (id CHAR(36) NOT NULL, customer_id CHAR(36) NOT NULL, kind VARCHAR(40) NOT NULL, subject_id VARCHAR(100) DEFAULT NULL, channel VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL, error VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_notification_customer (customer_id, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE paddle_event (event_id VARCHAR(64) NOT NULL, event_type VARCHAR(64) NOT NULL, occurred_at DATETIME DEFAULT NULL, payload LONGTEXT NOT NULL, received_at DATETIME NOT NULL, processed_at DATETIME DEFAULT NULL, error VARCHAR(1000) DEFAULT NULL, PRIMARY KEY (event_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE reservation (id CHAR(36) NOT NULL, api_key_id CHAR(36) DEFAULT NULL, amount BIGINT NOT NULL, status VARCHAR(10) NOT NULL, request_id VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, closed_at DATETIME DEFAULT NULL, wallet_id CHAR(36) NOT NULL, INDEX idx_reservation_status_expires (status, expires_at), INDEX idx_reservation_wallet (wallet_id, status), INDEX IDX_42C84955712520F3 (wallet_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE topup (id CHAR(36) NOT NULL, wallet_type VARCHAR(20) NOT NULL, package_id VARCHAR(50) NOT NULL, amount BIGINT NOT NULL, price_id VARCHAR(64) NOT NULL, paddle_transaction_id VARCHAR(64) DEFAULT NULL, checkout_url VARCHAR(1000) DEFAULT NULL, status VARCHAR(20) NOT NULL, refunded_amount BIGINT DEFAULT 0 NOT NULL, credit_lot_id CHAR(36) DEFAULT NULL, created_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, customer_id CHAR(36) NOT NULL, INDEX idx_topup_customer_created (customer_id, created_at), UNIQUE INDEX uniq_topup_paddle_txn (paddle_transaction_id), INDEX IDX_FF89C2989395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE usage_record (id CHAR(36) NOT NULL, customer_id CHAR(36) NOT NULL, api_key_id CHAR(36) DEFAULT NULL, ledger_entry_id CHAR(36) DEFAULT NULL, model VARCHAR(100) NOT NULL, upstream_model VARCHAR(100) NOT NULL, wallet_type VARCHAR(20) NOT NULL, prompt_tokens INT NOT NULL, completion_tokens INT NOT NULL, total_tokens INT NOT NULL, usage_estimated TINYINT NOT NULL, cost BIGINT NOT NULL, upstream_cost BIGINT NOT NULL, price_snapshot JSON NOT NULL, upstream_request_id VARCHAR(100) DEFAULT NULL, request_id VARCHAR(64) NOT NULL, latency_ms INT NOT NULL, status VARCHAR(30) NOT NULL, stream TINYINT NOT NULL, upstream_status INT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_usage_customer_created (customer_id, created_at), INDEX idx_usage_model_created (model, created_at), INDEX idx_usage_created (created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE verification_token (id CHAR(36) NOT NULL, purpose VARCHAR(20) NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, customer_id CHAR(36) NOT NULL, UNIQUE INDEX uniq_verification_token_hash (token_hash), INDEX IDX_C1CC006B9395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE wallet (id CHAR(36) NOT NULL, type VARCHAR(20) NOT NULL, balance BIGINT DEFAULT 0 NOT NULL, reserved BIGINT DEFAULT 0 NOT NULL, balance_after_last_topup BIGINT DEFAULT 0 NOT NULL, last_topup_at DATETIME DEFAULT NULL, threshold_notified_at DATETIME DEFAULT NULL, zero_notified_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, customer_id CHAR(36) NOT NULL, UNIQUE INDEX uniq_wallet_customer_type (customer_id, type), INDEX IDX_7C68921F9395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, headers LONGTEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE cache_items (item_id VARBINARY(255) NOT NULL, item_data MEDIUMBLOB NOT NULL, item_lifetime INT UNSIGNED DEFAULT NULL, item_time INT UNSIGNED NOT NULL, PRIMARY KEY (item_id))');
        $this->addSql('ALTER TABLE api_key ADD CONSTRAINT FK_C912ED9D9395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE credit_lot ADD CONSTRAINT FK_A4FA0D1F712520F3 FOREIGN KEY (wallet_id) REFERENCES wallet (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE ledger_entry ADD CONSTRAINT FK_64272A69712520F3 FOREIGN KEY (wallet_id) REFERENCES wallet (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE lot_consumption ADD CONSTRAINT FK_798B9B45EB264CB8 FOREIGN KEY (ledger_entry_id) REFERENCES ledger_entry (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE lot_consumption ADD CONSTRAINT FK_798B9B4599FD4496 FOREIGN KEY (credit_lot_id) REFERENCES credit_lot (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE reservation ADD CONSTRAINT FK_42C84955712520F3 FOREIGN KEY (wallet_id) REFERENCES wallet (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE topup ADD CONSTRAINT FK_FF89C2989395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE verification_token ADD CONSTRAINT FK_C1CC006B9395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE wallet ADD CONSTRAINT FK_7C68921F9395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');

        // The ledger and its lot allocations are append-only.
        foreach (['ledger_entry', 'lot_consumption'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $event) {
                $this->addSql(\sprintf(
                    'CREATE TRIGGER %1$s_no_%2$s BEFORE %3$s ON %1$s FOR EACH ROW SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'%1$s is immutable\'',
                    $table,
                    strtolower($event),
                    $event,
                ));
            }
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function down(Schema $schema): void
    {
        foreach (['ledger_entry', 'lot_consumption'] as $table) {
            foreach (['update', 'delete'] as $event) {
                $this->addSql(\sprintf('DROP TRIGGER IF EXISTS %s_no_%s', $table, $event));
            }
        }
        $this->addSql('ALTER TABLE api_key DROP FOREIGN KEY FK_C912ED9D9395C3F3');
        $this->addSql('ALTER TABLE credit_lot DROP FOREIGN KEY FK_A4FA0D1F712520F3');
        $this->addSql('ALTER TABLE ledger_entry DROP FOREIGN KEY FK_64272A69712520F3');
        $this->addSql('ALTER TABLE lot_consumption DROP FOREIGN KEY FK_798B9B45EB264CB8');
        $this->addSql('ALTER TABLE lot_consumption DROP FOREIGN KEY FK_798B9B4599FD4496');
        $this->addSql('ALTER TABLE reservation DROP FOREIGN KEY FK_42C84955712520F3');
        $this->addSql('ALTER TABLE topup DROP FOREIGN KEY FK_FF89C2989395C3F3');
        $this->addSql('ALTER TABLE verification_token DROP FOREIGN KEY FK_C1CC006B9395C3F3');
        $this->addSql('ALTER TABLE wallet DROP FOREIGN KEY FK_7C68921F9395C3F3');
        $this->addSql('DROP TABLE api_key');
        $this->addSql('DROP TABLE credit_lot');
        $this->addSql('DROP TABLE customer');
        $this->addSql('DROP TABLE idempotency_record');
        $this->addSql('DROP TABLE ledger_entry');
        $this->addSql('DROP TABLE lot_consumption');
        $this->addSql('DROP TABLE notification_log');
        $this->addSql('DROP TABLE paddle_event');
        $this->addSql('DROP TABLE reservation');
        $this->addSql('DROP TABLE topup');
        $this->addSql('DROP TABLE usage_record');
        $this->addSql('DROP TABLE verification_token');
        $this->addSql('DROP TABLE wallet');
        $this->addSql('DROP TABLE messenger_messages');
        $this->addSql('DROP TABLE cache_items');
    }
}
