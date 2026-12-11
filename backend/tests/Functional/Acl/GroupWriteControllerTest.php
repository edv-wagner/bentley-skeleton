<?php

declare(strict_types=1);

namespace App\Tests\Functional\Acl;

use App\Account\Domain\User;
use App\Acl\Domain\PermissionCatalog;
use App\Acl\Domain\UserGroup;
use App\Tests\Functional\ApiTestCase;

/**
 * The group write endpoints: create, update, set-roles, set-members, delete.
 */
final class GroupWriteControllerTest extends ApiTestCase
{
    private const string ROLE = 'ROLE_TEST_GROUP_ADMIN';
    private const string CARRIED = 'ROLE_TEST_CARRIED';

    public function testAnonymousCallersAreRefused(): void
    {
        $this->json('POST', '/api/v1/admin/groups', ['name' => 'nope']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testACallerWithoutThePermissionIsRefused(): void
    {
        $this->logIn($this->createUser('nobody'));

        $this->json('POST', '/api/v1/admin/groups', ['name' => 'nope'], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
    }

    public function testItCreatesRenamesAndDeletesAGroup(): void
    {
        $this->logIn($this->groupAdmin());

        $id = $this->createGroup('first-name');

        $this->json('PATCH', "/api/v1/admin/groups/{$id}", [
            'name' => 'second-name',
            'description' => 'Renamed by a test',
        ], $this->csrfHeader());
        self::assertResponseIsSuccessful();
        self::assertSame('second-name', $this->responseJson()['name']);

        $this->json('DELETE', "/api/v1/admin/groups/{$id}", [], $this->csrfHeader());
        self::assertResponseIsSuccessful();
        self::assertNull($this->em->getRepository(UserGroup::class)->findOneBy(['name' => 'second-name']));
    }

    /**
     * Creating and editing a group are changes to who can become what, and they were the only
     * group writes that left no record: the actor was received by the controller and dropped.
     */
    public function testCreatingAGroupIsAuditedWithItsActor(): void
    {
        $admin = $this->groupAdmin();
        $this->logIn($admin);

        $id = $this->createGroup('audited-creation');

        $event = $this->lastGroupEvent($admin, 'create_group');
        self::assertSame('audited-creation', $event['group'] ?? null);
        self::assertSame($id, $event['groupId'] ?? null);
    }

    public function testEditingAGroupIsAuditedWithItsActorAndWhatChanged(): void
    {
        $admin = $this->groupAdmin();
        $this->logIn($admin);
        $id = $this->createGroup('before-name');

        $this->json('PATCH', "/api/v1/admin/groups/{$id}", [
            'name' => 'after-name',
            'description' => 'Now described',
        ], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $event = $this->lastGroupEvent($admin, 'update_group');
        self::assertSame($id, $event['groupId'] ?? null);
        self::assertSame(['name' => 'before-name', 'description' => null], $event['before'] ?? null);
        self::assertSame(['name' => 'after-name', 'description' => 'Now described'], $event['after'] ?? null);
    }

    public function testItRefusesADuplicateName(): void
    {
        $this->logIn($this->groupAdmin());
        $this->createGroup('taken-name');

        $this->json('POST', '/api/v1/admin/groups', ['name' => 'taken-name'], $this->csrfHeader());

        self::assertResponseStatusCodeSame(409);
    }

    public function testItReplacesTheRoleSet(): void
    {
        $this->logIn($this->groupAdmin());
        $id = $this->createGroup('role-carrier');

        $this->json('PUT', "/api/v1/admin/groups/{$id}/roles", ['roles' => [self::CARRIED]], $this->csrfHeader());

        self::assertResponseIsSuccessful();
        self::assertSame([self::CARRIED], $this->responseJson()['roles']);
    }

    /**
     * Group membership is a grant route: everyone in the group inherits its roles. So the same
     * ceiling applies as for role permissions — otherwise `group.update` promotes anyone.
     */
    public function testItRefusesToAttachARoleCarryingAPermissionTheCallerDoesNotHold(): void
    {
        // groupAdmin() first: it creates CARRIED, and a permission cannot attach to a role
        // that does not exist yet.
        $admin = $this->groupAdmin();
        $this->grantRolePermission(self::CARRIED, PermissionCatalog::USER_DELETE);
        $this->logIn($admin);
        $id = $this->createGroup('escalation-attempt');

        $this->json('PUT', "/api/v1/admin/groups/{$id}/roles", ['roles' => [self::CARRIED]], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * A member added through a group must gain its access on the next request, and a member
     * removed must lose it — the second half is the one that fails silently if the cache of
     * the person who LEFT is not invalidated.
     */
    public function testMembershipGrantsAndThenRemovesInheritedAccess(): void
    {
        $admin = $this->groupAdmin();
        $this->grantRolePermission(self::CARRIED, PermissionCatalog::ROLE_READ);
        $member = $this->createUser('member');

        $this->logIn($admin);
        $id = $this->createGroup('access-granting');
        $this->json('PUT', "/api/v1/admin/groups/{$id}/roles", ['roles' => [self::CARRIED]], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->json('PUT', "/api/v1/admin/groups/{$id}/members", [
            'members' => [$member->id()->toRfc4122()],
        ], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->logOut();
        $this->logIn($member);
        $this->json('GET', '/api/v1/admin/roles');
        self::assertResponseIsSuccessful('membership must grant the group\'s roles');

        // Now remove them, by sending an empty list.
        $this->logOut();
        $this->logIn($admin);
        $this->json('PUT', "/api/v1/admin/groups/{$id}/members", ['members' => []], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->logOut();
        $this->logIn($member);
        $this->json('GET', '/api/v1/admin/roles');
        self::assertResponseStatusCodeSame(
            403,
            'Removing a member must invalidate THEIR cache. Invalidating only the new list '
            .'leaves the person who left still holding the access, which is a revocation that '
            .'silently did not happen.',
        );
    }

    /**
     * The audit event of a membership change names who joined and who left, not only how many
     * members there are afterwards: "memberCount: 3" cannot answer "who was added to the
     * administrators group at 03:12?".
     */
    public function testItRecordsWhoJoinedAndWhoLeftInTheAuditEvent(): void
    {
        $admin = $this->groupAdmin();
        $stays = $this->createUser('stays');
        $leaves = $this->createUser('leaves');
        $joins = $this->createUser('joins');

        $this->logIn($admin);
        $id = $this->createGroup('audited-membership');

        $this->json('PUT', "/api/v1/admin/groups/{$id}/members", [
            'members' => [$stays->id()->toRfc4122(), $leaves->id()->toRfc4122()],
        ], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->json('PUT', "/api/v1/admin/groups/{$id}/members", [
            'members' => [$stays->id()->toRfc4122(), $joins->id()->toRfc4122()],
        ], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $payload = $this->em->getConnection()->fetchOne(
            "SELECT payload FROM security_event WHERE type = 'role_assigned' AND actor_id = :actor AND payload->>'group' = :group ORDER BY id DESC LIMIT 1",
            ['actor' => $admin->id()->toRfc4122(), 'group' => 'audited-membership'],
        );
        self::assertIsString($payload);

        /** @var array<string, mixed> $event */
        $event = json_decode($payload, true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame([$joins->id()->toRfc4122()], $event['added'] ?? null);
        self::assertSame([$leaves->id()->toRfc4122()], $event['removed'] ?? null);
    }

    public function testItListsTheCurrentMembers(): void
    {
        $admin = $this->groupAdmin();
        $this->grantRolePermission(self::ROLE, PermissionCatalog::GROUP_READ);
        $member = $this->createUser('listed-member');
        $this->logIn($admin);
        $id = $this->createGroup('listable');

        $this->json('PUT', "/api/v1/admin/groups/{$id}/members", [
            'members' => [$member->id()->toRfc4122()],
        ], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->json('GET', "/api/v1/admin/groups/{$id}/members");

        self::assertResponseIsSuccessful();
        self::assertSame([$member->username()], $this->column($this->pageJson()['items'], 'username'));
    }

    public function testItRefusesAMemberThatDoesNotExist(): void
    {
        $this->logIn($this->groupAdmin());
        $id = $this->createGroup('bad-member');

        $this->json('PUT', "/api/v1/admin/groups/{$id}/members", [
            'members' => ['01920000-0000-7000-8000-000000000000'],
        ], $this->csrfHeader());

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastGroupEvent(User $actor, string $action): array
    {
        $payload = $this->em->getConnection()->fetchOne(
            "SELECT payload FROM security_event WHERE actor_id = :actor AND payload->>'action' = :action ORDER BY id DESC LIMIT 1",
            ['actor' => $actor->id()->toRfc4122(), 'action' => $action],
        );
        self::assertIsString($payload, \sprintf('no "%s" event was recorded for the actor', $action));

        /** @var array<string, mixed> $event */
        $event = json_decode($payload, true, flags: \JSON_THROW_ON_ERROR);

        return $event;
    }

    private function createGroup(string $name): string
    {
        $this->json('POST', '/api/v1/admin/groups', ['name' => $name], $this->csrfHeader());
        self::assertResponseStatusCodeSame(201);

        return $this->responseString('id');
    }

    private function groupAdmin(): User
    {
        $caller = $this->createUser('group-admin');
        $this->assignRole($caller, self::ROLE);
        $this->assignRole($this->createUser('carried-seed'), self::CARRIED);

        foreach ([
            PermissionCatalog::GROUP_CREATE,
            PermissionCatalog::GROUP_UPDATE,
            PermissionCatalog::GROUP_DELETE,
            PermissionCatalog::ROLE_READ,
        ] as $permission) {
            $this->grantRolePermission(self::ROLE, $permission);
        }

        return $caller;
    }
}
