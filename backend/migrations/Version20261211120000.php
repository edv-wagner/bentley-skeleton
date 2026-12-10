<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bind a refresh-token family to the CSRF token it was issued with (ADR-0054, finding #55).
 *
 * The column holds a SHA-256 of the token, never the token. It is nullable on purpose: every
 * row that exists now was issued before the binding, has no hash to compare with, and is accepted
 * once and bound from its first rotation on. Tokens live 30 days, so the unbound rows are gone by
 * themselves within that time.
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add refresh_token.csrf_hash; existing rows stay unbound until their next rotation (ADR-0054).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE refresh_token ADD csrf_hash VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE refresh_token DROP csrf_hash');
    }
}
