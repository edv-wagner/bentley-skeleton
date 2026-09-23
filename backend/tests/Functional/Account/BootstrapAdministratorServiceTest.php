<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Application\Service\BootstrapAdministratorService;
use App\Acl\Domain\Role;
use App\Tests\Functional\ApiTestCase;

/**
 * The one path that grants ROLE_SUPER_ADMIN without a caller who already holds it.
 *
 * Functional rather than unit, on purpose: what matters is that the created account really
 * ends up holding the role in the database and that the second call really refuses. Both are
 * facts about the ACL tables, and a test built from doubles would assert that this class
 * calls the collaborators it was written to call — which is a restatement, not a test.
 */
final class BootstrapAdministratorServiceTest extends ApiTestCase
{
    public function testItCreatesAnAdministratorWhenThereIsNone(): void
    {
        $this->ensureBaselineRole();

        $created = $this->bootstrap()('first-admin');

        self::assertNotNull($created);
        self::assertSame('first-admin', $created->username);
        // Shown once and never stored: the caller has to be able to hand it over.
        self::assertNotSame('', $created->temporaryPassword);

        $roles = $this->em->getConnection()->fetchFirstColumn(
            'SELECT r.name FROM role r JOIN user_role ur ON ur.role_id = r.id WHERE ur.user_id = ?',
            [$created->userId],
        );
        self::assertContains(Role::SUPER_ADMIN, $roles);
    }

    public function testItRefusesOnceAnAdministratorExists(): void
    {
        $this->ensureBaselineRole();

        self::assertNotNull($this->bootstrap()('first-admin'));

        // Null, not an exception: the installer calls this on every deploy, and "there is
        // already an administrator" is the expected answer on every run after the first.
        self::assertNull($this->bootstrap()('second-admin'));
    }

    private function bootstrap(): BootstrapAdministratorService
    {
        /** @var BootstrapAdministratorService $service */
        $service = self::getContainer()->get(BootstrapAdministratorService::class);

        return $service;
    }
}
