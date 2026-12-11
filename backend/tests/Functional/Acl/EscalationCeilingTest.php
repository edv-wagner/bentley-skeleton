<?php

declare(strict_types=1);

namespace App\Tests\Functional\Acl;

use App\Account\Domain\User;
use App\Acl\Application\AclFacade;
use App\Acl\Domain\GroupMembership;
use App\Acl\Domain\PermissionCatalog;
use App\Acl\Domain\Role;
use App\Acl\Domain\UserGroup;
use App\Tests\Functional\ApiTestCase;

/**
 * Delegated administrators cannot reach ROLE_SUPER_ADMIN, or anything else they do not hold,
 * through any route (ADR-0047).
 *
 * `group.update`, `group.delete`, `permission.grant` and `permission.revoke` are each a licence
 * to change one kind of thing. Before the ceiling was shared, only two of the routes to a role
 * checked what the caller held; the others let a holder of one narrow permission promote
 * themselves to super administrator, or demote everyone who was one.
 */
final class EscalationCeilingTest extends ApiTestCase
{
    // ---------------------------------------------------------------- group members

    public function testGroupUpdateAloneCannotJoinAGroupCarryingSuperAdmin(): void
    {
        $actor = $this->createDelegate('manager', PermissionCatalog::GROUP_UPDATE);
        $group = $this->group('admins', Role::SUPER_ADMIN);
        $this->logIn($actor);

        $this->putMembers($group, [$actor]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->memberships($group), 'the actor must not have been added');
    }

    public function testGroupUpdateAloneCannotAddAnAccompliceToAGroupCarryingMoreThanTheyHold(): void
    {
        $actor = $this->createDelegate('manager', PermissionCatalog::GROUP_UPDATE);
        $accomplice = $this->createUser('accomplice');
        $this->roleWith('ROLE_TEST_DELETER', PermissionCatalog::USER_DELETE);
        $group = $this->group('deleters', 'ROLE_TEST_DELETER');
        $this->logIn($actor);

        $this->putMembers($group, [$accomplice]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->memberships($group));
    }

    public function testGroupUpdateStillAddsAMemberToAGroupCarryingOnlyWhatTheActorHolds(): void
    {
        $actor = $this->createDelegate('manager', PermissionCatalog::GROUP_UPDATE, PermissionCatalog::ROLE_READ);
        $member = $this->createUser('member');
        $this->roleWith('ROLE_TEST_READER', PermissionCatalog::ROLE_READ);
        $group = $this->group('readers', 'ROLE_TEST_READER');
        $this->logIn($actor);

        $this->putMembers($group, [$member]);

        self::assertResponseIsSuccessful();
        self::assertSame([$member->id()->toRfc4122()], $this->memberships($group));
    }

    public function testGroupUpdateAloneCannotRemoveASuperAdministratorFromAGroup(): void
    {
        $admin = $this->createSuperAdmin('admin');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$admin]);
        $this->logIn($this->createDelegate('manager', PermissionCatalog::GROUP_UPDATE));

        $this->putMembers($group, []);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([$admin->id()->toRfc4122()], $this->memberships($group));
    }

    public function testTheLastActiveSuperAdministratorCannotLeaveTheGroupThatMakesThemOne(): void
    {
        $only = $this->createUser('only');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$only]);
        $this->logIn($only);

        $this->putMembers($group, []);

        self::assertResponseStatusCodeSame(409);
        self::assertSame([$only->id()->toRfc4122()], $this->memberships($group));
    }

    public function testASuperAdministratorMayRemoveAnotherFromTheGroupWhileOneRemains(): void
    {
        $actor = $this->createSuperAdmin('actor');
        $other = $this->createUser('other');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$other]);
        $this->logIn($actor);

        $this->putMembers($group, []);

        self::assertResponseIsSuccessful();
    }

    // ---------------------------------------------------------------- group roles and deletion

    public function testPermissionGrantDoesNotLetAGroupEditorAttachSuperAdminToAGroup(): void
    {
        $actor = $this->createDelegate('editor', PermissionCatalog::GROUP_UPDATE, PermissionCatalog::PERMISSION_GRANT);
        $group = $this->group('target');
        $this->logIn($actor);

        $this->json('PUT', $this->groupUrl($group).'/roles', ['roles' => [Role::SUPER_ADMIN]], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
    }

    public function testGroupUpdateAloneCannotStripSuperAdminFromAGroup(): void
    {
        $admin = $this->createSuperAdmin('admin');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$admin]);
        $this->logIn($this->createDelegate('editor', PermissionCatalog::GROUP_UPDATE));

        $this->json('PUT', $this->groupUrl($group).'/roles', ['roles' => []], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheLastActiveSuperAdministratorCannotStripSuperAdminFromTheirGroup(): void
    {
        $only = $this->createUser('only');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$only]);
        $this->logIn($only);

        $this->json('PUT', $this->groupUrl($group).'/roles', ['roles' => []], $this->csrfHeader());

        self::assertResponseStatusCodeSame(409);
    }

    public function testGroupDeleteAloneCannotDeleteAGroupCarryingSuperAdmin(): void
    {
        $admin = $this->createSuperAdmin('admin');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$admin]);
        $this->logIn($this->createDelegate('deleter', PermissionCatalog::GROUP_DELETE));

        $this->json('DELETE', $this->groupUrl($group), [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->em->getRepository(UserGroup::class)->find($group->id()));
    }

    public function testTheLastActiveSuperAdministratorCannotDeleteTheGroupThatMakesThemOne(): void
    {
        $only = $this->createUser('only');
        $group = $this->group('admins', Role::SUPER_ADMIN, [$only]);
        $this->logIn($only);

        $this->json('DELETE', $this->groupUrl($group), [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(409);
        self::assertNotNull($this->em->getRepository(UserGroup::class)->find($group->id()));
    }

    public function testGroupDeleteStillDeletesAnOrdinaryGroup(): void
    {
        $group = $this->group('ordinary');
        $this->logIn($this->createDelegate('deleter', PermissionCatalog::GROUP_DELETE));

        $this->json('DELETE', $this->groupUrl($group), [], $this->csrfHeader());

        self::assertResponseIsSuccessful();
    }

    // ---------------------------------------------------------------- assigning a role

    public function testPermissionGrantAloneCannotAssignSuperAdminToYourself(): void
    {
        $actor = $this->createDelegate('granter', PermissionCatalog::PERMISSION_GRANT);
        $this->logIn($actor);

        $this->json('POST', $this->userUrl($actor).'/roles', ['role' => Role::SUPER_ADMIN], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertNotContains(Role::SUPER_ADMIN, $this->directRoleNames($actor));
    }

    public function testPermissionGrantAloneCannotAssignARoleCarryingWhatTheyDoNotHold(): void
    {
        $actor = $this->createDelegate('granter', PermissionCatalog::PERMISSION_GRANT);
        $this->roleWith('ROLE_TEST_DELETER', PermissionCatalog::USER_DELETE);
        $this->logIn($actor);

        $this->json('POST', $this->userUrl($actor).'/roles', ['role' => 'ROLE_TEST_DELETER'], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString(PermissionCatalog::USER_DELETE, $this->responseString('detail'));
    }

    public function testASuperAdministratorMayAssignSuperAdministrator(): void
    {
        $target = $this->createUser('target');
        $this->logIn($this->createSuperAdmin('actor'));

        $this->json('POST', $this->userUrl($target).'/roles', ['role' => Role::SUPER_ADMIN], $this->csrfHeader());

        self::assertResponseStatusCodeSame(201);
    }

    // ---------------------------------------------------------------- revoking a role

    public function testPermissionRevokeAloneCannotStripSuperAdminFromASuperAdministrator(): void
    {
        $admin = $this->createSuperAdmin('admin');
        $this->logIn($this->createDelegate('revoker', PermissionCatalog::PERMISSION_REVOKE));

        $this->json('DELETE', $this->userUrl($admin).'/roles/'.Role::SUPER_ADMIN, [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertContains(Role::SUPER_ADMIN, $this->directRoleNames($admin));
    }

    public function testPermissionRevokeAloneCannotStripARoleCarryingWhatTheyDoNotHold(): void
    {
        $holder = $this->createUser('holder');
        $this->roleWith('ROLE_TEST_DELETER', PermissionCatalog::USER_DELETE);
        $this->assignRole($holder, 'ROLE_TEST_DELETER');
        $this->logIn($this->createDelegate('revoker', PermissionCatalog::PERMISSION_REVOKE));

        $this->json('DELETE', $this->userUrl($holder).'/roles/ROLE_TEST_DELETER', [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertContains('ROLE_TEST_DELETER', $this->directRoleNames($holder));
    }

    public function testTheLastActiveSuperAdministratorCannotRevokeTheirOwnRole(): void
    {
        $only = $this->createSuperAdmin('only');
        $this->logIn($only);

        $this->json('DELETE', $this->userUrl($only).'/roles/'.Role::SUPER_ADMIN, [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(409);
        self::assertContains(Role::SUPER_ADMIN, $this->directRoleNames($only));
    }

    public function testASuperAdministratorMayRevokeSuperAdminFromAnotherWhileOneRemains(): void
    {
        $other = $this->createSuperAdmin('other');
        $this->logIn($this->createSuperAdmin('actor'));

        $this->json('DELETE', $this->userUrl($other).'/roles/'.Role::SUPER_ADMIN, [], $this->csrfHeader());

        self::assertResponseIsSuccessful();
        self::assertNotContains(Role::SUPER_ADMIN, $this->directRoleNames($other));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param list<User> $members
     */
    private function putMembers(UserGroup $group, array $members): void
    {
        $this->json('PUT', $this->groupUrl($group).'/members', [
            'members' => array_map(static fn (User $u): string => $u->id()->toRfc4122(), $members),
        ], $this->csrfHeader());
    }

    /**
     * @return list<string> user ids, as stored
     */
    private function memberships(UserGroup $group): array
    {
        $this->em->clear();

        $rows = $this->em->getRepository(GroupMembership::class)->findBy(['group' => $group->id()]);

        return array_values(array_map(static fn (GroupMembership $m): string => $m->userId()->toRfc4122(), $rows));
    }

    /**
     * @return list<string>
     */
    private function directRoleNames(User $user): array
    {
        $this->em->clear();

        return self::getContainer()->get(AclFacade::class)->directRoleNamesOf($user->id());
    }

    /**
     * A group carrying the named role, with the given members.
     *
     * @param list<User> $members
     */
    private function group(string $name, ?string $roleName = null, array $members = []): UserGroup
    {
        $group = new UserGroup($name.'-'.bin2hex(random_bytes(3)), $this->clock->now());

        if (null !== $roleName) {
            $group->assignRole($this->roleNamed($roleName));
        }

        $this->em->persist($group);
        $this->em->flush();

        foreach ($members as $member) {
            $this->em->persist(new GroupMembership($member->id(), $group, $this->clock->now()));
            $member->bumpAclVersion();
        }

        $this->em->flush();

        return $group;
    }

    private function roleNamed(string $name): Role
    {
        $this->ensureBaselineRole();
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => $name]);

        if (!$role instanceof Role) {
            $role = new Role($name, $this->clock->now());
            $this->em->persist($role);
            $this->em->flush();
        }

        return $role;
    }

    private function roleWith(string $name, string ...$permissions): Role
    {
        $role = $this->roleNamed($name);

        foreach ($permissions as $permission) {
            $role->grant($this->permission($permission));
        }

        $this->em->flush();

        return $role;
    }

    private function groupUrl(UserGroup $group): string
    {
        return '/api/v1/admin/groups/'.$group->id()->toRfc4122();
    }

    private function userUrl(User $user): string
    {
        return '/api/v1/admin/users/'.$user->id()->toRfc4122();
    }
}
