<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Revoke every live refresh token, because no browser can present one any more (ADR-0059).
 *
 * The auth cookies were renamed with this release, and the application reads only the new
 * names. A session started before the deploy therefore ends at the deploy: its refresh token
 * sits in a cookie nobody reads. Without this it would still count as live for up to thirty
 * days — listed on every user's sessions screen as a device they cannot recognise, and counted
 * in frische_sessions_active.
 *
 * down() is empty on purpose. Un-revoking would bring back sessions that only an old cookie
 * name could use, and would also bring back any session a user had signed out of in between.
 * Rolling the code back signs everybody out once more; that is the price, and it is written
 * down in docs/OPERATIONS.md.
 */
final class Version20261012120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Revoke the refresh tokens issued under the previous cookie names (ADR-0059).';
    }

    public function up(Schema $schema): void
    {
        // The columns hold UTC without a zone (ADR-0053); NOW() AT TIME ZONE 'UTC' says so rather
        // than relying on the server's TimeZone setting.
        $this->addSql("UPDATE refresh_token SET revoked_at = NOW() AT TIME ZONE 'UTC' WHERE revoked_at IS NULL AND used_at IS NULL AND expires_at > NOW() AT TIME ZONE 'UTC'");
    }

    public function down(Schema $schema): void
    {
    }
}
