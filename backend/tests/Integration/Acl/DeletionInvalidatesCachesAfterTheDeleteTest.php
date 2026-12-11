<?php

declare(strict_types=1);

namespace App\Tests\Integration\Acl;

use App\Account\Domain\User;
use App\Acl\Application\AclCache;
use App\Acl\Application\PermissionResolver;
use App\Acl\Application\Service\DeleteGroupService;
use App\Acl\Application\Service\DeleteRoleService;
use App\Acl\Domain\GroupMembership;
use App\Acl\Domain\Permission;
use App\Acl\Domain\Role;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserRole;
use App\Shared\Domain\Clock;
use App\Tests\Support\RaceWindow;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Deleting a group or a role takes its permissions away from the people who held them on the
 * next request, and a decision made while the delete was running does not outlive it (ADR-0049).
 *
 * The cache key carries the user's `acl_version`, and a bump orphans every decision made under
 * the old one. That is only true if nothing is decided under the NEW version from the old state.
 * The delete services bumped first and deleted afterwards, in two commits, so a request landing
 * between them read the new version, computed its answer from the group and role that still
 * existed, and cached "granted" under a key that nothing would ever bump again.
 *
 * Each test sends exactly that request, with {@see RaceWindow}, at the moment the DELETE is
 * about to run: after whatever the service has committed so far, before the delete has.
 */
#[CoversClass(DeleteGroupService::class)]
#[CoversClass(DeleteRoleService::class)]
final class DeletionInvalidatesCachesAfterTheDeleteTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private PermissionResolver $resolver;
    private AclCache $cache;
    private string $permission;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->resolver = $container->get(PermissionResolver::class);
        $this->cache = $container->get(AclCache::class);
        $this->permission = 'probe.'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    public function testAMemberStopsHoldingWhatADeletedGroupGaveEvenIfAnotherRequestRacedTheDelete(): void
    {
        $member = $this->user();
        $role = $this->role();
        $group = new UserGroup('group-'.bin2hex(random_bytes(4)), $this->clock->now());
        $group->assignRole($role);
        $this->em->persist($group);
        $this->em->persist(new GroupMembership($member->id(), $group, $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertTrue($this->holds($member), 'Precondition: the member holds the permission through the group.');
        $this->em->clear();

        $window = $this->anotherRequestChecksJustBeforeTheDelete('user_group', $member);

        self::getContainer()->get(DeleteGroupService::class)($group->id(), Uuid::v7());

        self::assertTrue($window->fired(), 'The race window never opened: the service never deleted the group.');
        self::assertFalse(
            $this->holds($member),
            'a decision cached while the delete was running still grants after the group is gone',
        );
    }

    public function testAHolderStopsHoldingWhatADeletedRoleGaveEvenIfAnotherRequestRacedTheDelete(): void
    {
        $holder = $this->user();
        $role = $this->role();
        $this->em->persist(new UserRole($holder->id(), $role, $this->clock->now()));
        $this->em->flush();
        $this->em->clear();

        self::assertTrue($this->holds($holder), 'Precondition: the user holds the permission through the role.');
        $this->em->clear();

        $window = $this->anotherRequestChecksJustBeforeTheDelete('role', $holder);

        self::getContainer()->get(DeleteRoleService::class)($role->id(), Uuid::v7());

        self::assertTrue($window->fired(), 'The race window never opened: the service never deleted the role.');
        self::assertFalse(
            $this->holds($holder),
            'a decision cached while the delete was running still grants after the role is gone',
        );
    }

    public function testDeletingAGroupStillTakesEffectOnTheNextRequestWithNoRace(): void
    {
        $member = $this->user();
        $role = $this->role();
        $group = new UserGroup('group-'.bin2hex(random_bytes(4)), $this->clock->now());
        $group->assignRole($role);
        $this->em->persist($group);
        $this->em->persist(new GroupMembership($member->id(), $group, $this->clock->now()));
        $this->em->flush();
        $this->em->clear();
        self::assertTrue($this->holds($member));
        $this->em->clear();

        self::getContainer()->get(DeleteGroupService::class)($group->id(), Uuid::v7());

        self::assertFalse($this->holds($member));
    }

    // ------------------------------------------------------------------ the competing request

    /**
     * A request from the affected user, arriving when the DELETE is next in line.
     *
     * It is a request of its own: it starts with nothing memoised, and what it caches stays
     * cached for whoever asks next.
     */
    private function anotherRequestChecksJustBeforeTheDelete(string $table, User $user): RaceWindow
    {
        return RaceWindow::beforeStatement('/^DELETE FROM '.$table.' WHERE/', function () use ($user): void {
            $this->holds($user);

            // The other request has an identity map of its own. Whatever it loaded must not be
            // left in the one the delete is running in, which holds the role or group that is
            // about to go and would be asked to flush rows that point at it.
            $identityMap = $this->em->getUnitOfWork()->getIdentityMap();
            foreach ([UserRole::class, GroupMembership::class] as $class) {
                foreach ($identityMap[$class] ?? [] as $loaded) {
                    $this->em->detach($loaded);
                }
            }
        });
    }

    // ------------------------------------------------------------------ helpers

    /** The question asked by a fresh request, with nothing memoised. */
    private function holds(User $user): bool
    {
        $this->cache->forgetRequestScope();

        return $this->resolver->isGranted($user->id(), $this->permission);
    }

    private function role(): Role
    {
        $permission = new Permission($this->permission, $this->clock->now());
        $role = new Role('ROLE_PROBE_'.strtoupper(bin2hex(random_bytes(4))), $this->clock->now());
        $role->grant($permission);

        $this->em->persist($permission);
        $this->em->persist($role);
        $this->em->flush();

        return $role;
    }

    private function user(): User
    {
        $user = new User('acl-'.bin2hex(random_bytes(5)), 'x', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
