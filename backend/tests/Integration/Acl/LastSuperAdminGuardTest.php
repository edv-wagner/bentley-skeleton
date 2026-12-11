<?php

declare(strict_types=1);

namespace App\Tests\Integration\Acl;

use App\Account\Domain\User;
use App\Acl\Application\Service\EnsureBaselineRolesService;
use App\Acl\Application\Service\LastSuperAdminGuardService;
use App\Acl\Application\Service\SyncPermissionsService;
use App\Acl\Domain\AclException;
use App\Acl\Domain\GroupMembership;
use App\Acl\Domain\Role;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserRole;
use App\Shared\Domain\Clock;
use App\Shared\Domain\ProblemKind;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The installation keeps at least one active super administrator (ADR-0047).
 *
 * Against the real repositories, because the question "who holds ROLE_SUPER_ADMIN, directly or
 * through a group, and may they sign in?" spans three tables and one context boundary.
 */
#[CoversClass(LastSuperAdminGuardService::class)]
final class LastSuperAdminGuardTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private LastSuperAdminGuardService $guard;
    private Role $superAdmin;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->guard = $container->get(LastSuperAdminGuardService::class);

        $container->get(SyncPermissionsService::class)();
        $container->get(EnsureBaselineRolesService::class)();

        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => Role::SUPER_ADMIN]);
        self::assertInstanceOf(Role::class, $role);
        $this->superAdmin = $role;
    }

    public function testTheOnlyActiveSuperAdministratorCannotLoseTheRole(): void
    {
        $only = $this->superAdminUser('only');

        $this->expectLockoutRefusal(fn () => $this->guard->refuseRevokingRole($only->id(), $this->superAdmin));
    }

    public function testTheOnlyActiveSuperAdministratorCannotBeDeactivated(): void
    {
        $only = $this->superAdminUser('only');

        $this->expectLockoutRefusal(fn () => $this->guard->refuseDeactivating($only->id()));
    }

    public function testAnotherActiveSuperAdministratorMakesTheLossAcceptable(): void
    {
        $first = $this->superAdminUser('first');
        $this->superAdminUser('second');

        $this->inTransaction(fn () => $this->guard->refuseRevokingRole($first->id(), $this->superAdmin));
        $this->inTransaction(fn () => $this->guard->refuseDeactivating($first->id()));

        self::addToAssertionCount(1);
    }

    public function testASuspendedSuperAdministratorDoesNotCountAsOneWhoRemains(): void
    {
        $active = $this->superAdminUser('active');
        $suspended = $this->superAdminUser('suspended');
        $suspended->suspend();
        $this->em->flush();

        $this->expectLockoutRefusal(fn () => $this->guard->refuseDeactivating($active->id()));
    }

    public function testDeactivatingSomebodyWhoIsNotASuperAdministratorIsNotItsBusiness(): void
    {
        $this->superAdminUser('only');
        $other = $this->user('ordinary');

        $this->inTransaction(fn () => $this->guard->refuseDeactivating($other->id()));

        self::addToAssertionCount(1);
    }

    public function testNothingIsBlockedWhenThereAreNoActiveSuperAdministratorsToLose(): void
    {
        $nobody = $this->user('nobody');

        $this->inTransaction(fn () => $this->guard->refuseDeactivating($nobody->id()));
        $this->inTransaction(fn () => $this->guard->refuseRevokingRole($nobody->id(), $this->superAdmin));

        self::addToAssertionCount(1);
    }

    public function testRevokingTheDirectRoleIsFineWhenAGroupStillCarriesIt(): void
    {
        $only = $this->superAdminUser('both');
        $group = $this->groupCarryingSuperAdmin('admins', [$only]);

        $this->inTransaction(fn () => $this->guard->refuseRevokingRole($only->id(), $this->superAdmin));

        self::assertCount(1, $group->roles());
    }

    public function testTheOnlyHolderThroughAGroupCannotLoseTheGroup(): void
    {
        $only = $this->user('via-group');
        $group = $this->groupCarryingSuperAdmin('admins', [$only]);

        $this->expectLockoutRefusal(fn () => $this->guard->refuseLosingGroup($group, [$only->id()]));
    }

    public function testLeavingAGroupIsFineWhenTheRoleIsAlsoHeldDirectly(): void
    {
        $member = $this->superAdminUser('direct-and-group');
        $group = $this->groupCarryingSuperAdmin('admins', [$member]);

        $this->inTransaction(fn () => $this->guard->refuseLosingGroup($group, [$member->id()]));

        self::addToAssertionCount(1);
    }

    public function testLosingAGroupThatDoesNotCarrySuperAdminIsNotItsBusiness(): void
    {
        $only = $this->superAdminUser('only');
        $group = new UserGroup('plain', $this->clock->now());
        $this->em->persist($group);
        $this->em->flush();

        $this->inTransaction(fn () => $this->guard->refuseLosingGroup($group, [$only->id()]));

        self::addToAssertionCount(1);
    }

    /**
     * @param callable(): mixed $act
     */
    private function expectLockoutRefusal(callable $act): void
    {
        try {
            $this->inTransaction($act);
            self::fail('Expected the guard to refuse a change that leaves no active super administrator.');
        } catch (AclException $e) {
            self::assertSame(ProblemKind::Conflict, $e->kind());
        }
    }

    /**
     * The guard holds its lock until the caller's transaction ends, so it only runs inside one.
     *
     * @param callable(): mixed $act
     */
    private function inTransaction(callable $act): void
    {
        $this->em->wrapInTransaction($act);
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
    private function groupCarryingSuperAdmin(string $name, array $members): UserGroup
    {
        $group = new UserGroup($name.'-'.bin2hex(random_bytes(3)), $this->clock->now());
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
