<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Credit no longer expires: expires_at becomes nullable and is cleared for all live lots.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_lot_expiry ON credit_lot');
        $this->addSql('ALTER TABLE credit_lot CHANGE expires_at expires_at DATETIME DEFAULT NULL');
        // Live lots keep their credit forever. Lots already expired keep their date as history.
        $this->addSql('UPDATE credit_lot SET expires_at = NULL WHERE expired_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The original expiry dates are not kept; restore a backup instead.');
    }
}
