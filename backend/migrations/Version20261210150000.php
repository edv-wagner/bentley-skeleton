<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The marker that lets a revocation reach access tokens already issued (ADR-0048).
 *
 * Nullable with no default: NULL reads as "nothing has ever been revoked", which is true of
 * every existing row, so there is nothing to backfill and no table rewrite.
 */
final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.tokens_valid_after, the instant before which issued tokens stop counting (ADR-0048).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD tokens_valid_after TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP tokens_valid_after');
    }
}
