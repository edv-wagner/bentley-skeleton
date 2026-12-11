<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The failed sign-ins of an account, counted per source address, and the account's hourly count
 * (ADR-0050).
 *
 * `login_failure` starts empty: no source has failed yet, which is true of every existing account,
 * so nothing is backfilled. The two new `user` columns default to "no window open, nothing
 * counted", also true of every existing row; the default makes the NOT NULL column cheap to add.
 * A lock an account already carries in `user.locked_until` keeps counting until it ends.
 */
final class Version20261210180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add login_failure (failures per account and source) and user.failure_window_* (hourly account ceiling) (ADR-0050).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE login_failure (id UUID NOT NULL, failed_count INT NOT NULL, locked_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, source VARCHAR(64) NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_login_failure_user_source ON login_failure (user_id, source)');
        $this->addSql('CREATE INDEX IDX_31B61DBCA76ED395 ON login_failure (user_id)');
        $this->addSql('ALTER TABLE login_failure ADD CONSTRAINT FK_31B61DBCA76ED395 FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE "user" ADD failure_window_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE "user" ADD failure_window_started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE login_failure DROP CONSTRAINT FK_31B61DBCA76ED395');
        $this->addSql('DROP TABLE login_failure');
        $this->addSql('ALTER TABLE "user" DROP failure_window_count');
        $this->addSql('ALTER TABLE "user" DROP failure_window_started_at');
    }
}
