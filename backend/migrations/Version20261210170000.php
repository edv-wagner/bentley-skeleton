<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The TOTP time step of the last accepted code, so that a code is accepted once (ADR-0049).
 *
 * Nullable with no default: NULL reads as "no code has been accepted", which is true of every
 * existing row, so there is nothing to backfill and no table rewrite. The first code each
 * enrolled user presents after the deploy is accepted as before and sets the step.
 */
final class Version20261210170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.last_totp_timestep, the time step of the last accepted TOTP code (ADR-0049).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD last_totp_timestep INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP last_totp_timestep');
    }
}
