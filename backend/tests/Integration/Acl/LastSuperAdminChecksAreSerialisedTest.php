<?php

declare(strict_types=1);

namespace App\Tests\Integration\Acl;

use App\Account\Application\Service\ChangeUserStatusService;
use App\Account\Domain\User;
use App\Account\Domain\UserStatus;
use App\Acl\Application\Service\DeleteGroupService;
use App\Acl\Application\Service\EnsureBaselineRolesService;
use App\Acl\Application\Service\LastSuperAdminGuardService;
use App\Acl\Application\Service\RevokeRoleService;
use App\Acl\Application\Service\SyncPermissionsService;
use App\Acl\Domain\GroupMembership;
use App\Acl\Domain\Role;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserRole;
use App\Shared\Domain\Clock;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "At least one active super administrator remains" is checked and changed under one lock
 * (ADR-0049).
 *
 * The guard answers from the state it reads and the caller then writes, so two administrators
 * each removing a different one of the last two super administrators both read "one will remain"
 * and both write: none remains. Nothing a single request does can see that; what prevents it is
 * that the second request cannot read until the first has written and committed. These tests
 * stand at the moment of the write and ask a genuinely separate connection whether anyone else
 * could be reading the guard's answer right now. If the check-and-change were not serialised, it
 * could take the lock; held, it cannot.
 */
#[CoversClass(LastSuperAdminGuardService::class)]
final class LastSuperAdminChecksAreSerialisedTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private Role $superAdmin;
    private Connection $other;

    /** @var bool|null whether a second connection could take the guard's lock at the write */
    private ?bool $couldTake = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->couldTake = null;

        $container->get(SyncPermissionsService::class)();
        $container->get(EnsureBaselineRolesService::class)();

        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => Role::SUPER_ADMIN]);
        self::assertInstanceOf(Role::class, $role);
        $this->superAdmin = $role;

        // Not the application's connection, so what it sees is what another request would.
        $this->other = Sql::anotherConnection($this->em->getConnection());
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        $this->other->close();
        parent::tearDown();
    }

    public function testRevokingTheRoleHoldsTheLockAtTheWrite(): void
    {
        [$actor, $target] = [$this->superAdminUser('actor'), $this->superAdminUser('target')];
        $this->probeAt('/^DELETE FROM user_role/');

        (self::getContainer()->get(RevokeRoleService::class))($target->id(), Role::SUPER_ADMIN, $actor->id());

        $this->assertHeldAtTheWrite();
    }

    public function testDeletingAGroupHoldsTheLockAtTheWrite(): void
    {
        $actor = $this->superAdminUser('actor');
        $member = $this->user('member');
        $group = $this->groupCarryingSuperAdmin([$member]);
        $this->em->clear();
        $this->probeAt('/^DELETE FROM user_group WHERE/');

        (self::getContainer()->get(DeleteGroupService::class))($group->id(), $actor->id());

        $this->assertHeldAtTheWrite();
    }

    public function testSuspendingAnAccountHoldsTheLockAtTheWrite(): void
    {
        [$actor, $target] = [$this->superAdminUser('actor'), $this->superAdminUser('target')];
        $this->em->clear();
        $this->probeAt('/^UPDATE "user" SET .*status/');

        (self::getContainer()->get(ChangeUserStatusService::class))($target->id(), UserStatus::Suspended, $actor->id());

        $this->assertHeldAtTheWrite();
    }

    /**
     * @param non-empty-string $writePattern
     */
    private function probeAt(string $writePattern): void
    {
        RaceWindow::beforeStatement($writePattern, function (): void {
            $this->couldTake = (bool) $this->other->fetchOne(
                'SELECT pg_try_advisory_xact_lock(hashtextextended(:name, 0))',
                ['name' => LastSuperAdminGuardService::LOCK_NAME],
            );
        });
    }

    private function assertHeldAtTheWrite(): void
    {
        self::assertNotNull($this->couldTake, 'The write was never reached, so the lock was never probed.');
        self::assertFalse(
            $this->couldTake,
            'the last-super-administrator check and the change that follows it are not serialised: another request could have read the same state',
        );
    }

    private function user(string $label): User
    {
        $user = new User(\sprintf('%s-%s', $label, bin2hex(random_bytes(5))), 'not-a-real-hash', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function superAdminUser(string $label): User
    {
        $user = $this->user($label);
        $this->em->persist(new UserRole($user->id(), $this->superAdmin, $this->clock->now()));
        $this->em->flush();

        return $user;
    }

    /**
     * @param list<User> $members
     */
    private function groupCarryingSuperAdmin(array $members): UserGroup
    {
        $group = new UserGroup('admins-'.bin2hex(random_bytes(3)), $this->clock->now());
        $group->assignRole($this->superAdmin);
        $this->em->persist($group);
        $this->em->flush();

        foreach ($members as $member) {
            $this->em->persist(new GroupMembership($member->id(), $group, $this->clock->now()));
        }

        $this->em->flush();

        return $group;
    }
}
