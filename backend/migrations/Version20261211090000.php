<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Say how each recovery code's hash was computed, so keyed and plain ones can live side by side
 * (ADR-0052).
 *
 * Every existing row is a plain SHA-256, which is what the column default says. The plaintext of
 * those codes is gone, so they cannot be rewritten; they stay valid until they are used or their
 * owner generates a new set, and every code minted from now on is keyed.
 */
final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add mfa_recovery_code.hash_scheme; existing rows are plain SHA-256 (ADR-0052).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE mfa_recovery_code ADD hash_scheme VARCHAR(16) DEFAULT 'sha256' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mfa_recovery_code DROP hash_scheme');
    }
}
