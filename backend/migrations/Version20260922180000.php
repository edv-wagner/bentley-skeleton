<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The table that says a database may be destroyed (ADR-0045).
 *
 * The table is created everywhere, production included, and that is deliberate: the guard
 * reads the ROW, not the table. A production database gets the table from this migration and
 * never gets a row, so fixtures, `make db-reset` and the e2e suite refuse to touch it — while
 * a developer who forgets to mark a scratch database gets an error rather than a surprise.
 *
 * Writing the row is a separate, deliberate act: `bin/console app:database:mark-disposable`.
 * It is not seeded here, because a migration that marks every database it touches as
 * disposable would mark the one database that must never be.
 *
 * Singleton shape (`id = 1`), like `display_configuration` and `catalog_configuration`: there
 * is one answer per database, and a table that can hold two of them invites the question of
 * which one counts.
 */
final class Version20260922180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the disposable_database marker table (ADR-0045).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE disposable_database (id INT NOT NULL, marked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, note VARCHAR(255) NOT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE disposable_database');
    }
}
