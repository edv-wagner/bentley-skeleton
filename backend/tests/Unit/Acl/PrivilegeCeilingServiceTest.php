<?php

declare(strict_types=1);

namespace App\Tests\Unit\Acl;

use App\Acl\Application\AclCache;
use App\Acl\Application\PermissionResolver;
use App\Acl\Application\Service\ListClassLevelPermissionsService;
use App\Acl\Application\Service\PrivilegeCeilingService;
use App\Acl\Domain\AclException;
use App\Acl\Domain\Permission;
use App\Acl\Domain\PermissionCatalog;
use App\Acl\Domain\Role;
use App\Acl\Domain\SubjectSet;
use App\Shared\Domain\ProblemKind;
use App\Tests\Unit\Acl\Double\FixedClock;
use App\Tests\Unit\Acl\Double\InMemoryAclEntryRepository;
use App\Tests\Unit\Acl\Double\StubAclVersionProvider;
use App\Tests\Unit\Acl\Double\StubRoleRepository;
use App\Tests\Unit\Acl\Double\StubSubjectRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * The escalation ceiling (ADR-0047): an actor may only attach, detach or act on what they hold.
 */
#[CoversClass(PrivilegeCeilingService::class)]
final class PrivilegeCeilingServiceTest extends TestCase
{
    private StubRoleRepository $roles;
    private StubSubjectRepository $subjects;
    private FixedClock $clock;
    private PrivilegeCeilingService $ceiling;

    protected function setUp(): void
    {
        $this->roles = new StubRoleRepository();
        $this->subjects = new StubSubjectRepository();
        $this->clock = new FixedClock();
        $entries = new InMemoryAclEntryRepository();

        $resolver = new PermissionResolver(
            $entries,
            $this->roles,
            $this->subjects,
            $this->clock,
            new AclCache(new ArrayAdapter(), new StubAclVersionProvider(), $this->clock),
        );

        $this->ceiling = new PrivilegeCeilingService(
            $resolver,
            $this->subjects,
            new ListClassLevelPermissionsService($resolver, $this->subjects, $entries),
        );
    }

    public function testASuperAdministratorMayAttachAnyRoleIncludingSuperAdmin(): void
    {
        $actor = $this->superAdmin();

        $this->ceiling->refuseRole($this->role(Role::SUPER_ADMIN), $actor);
        $this->ceiling->refuseRole($this->role('ROLE_X', PermissionCatalog::USER_DELETE), $actor);

        $this->expectNotToPerformAssertions();
    }

    public function testNobodyButASuperAdministratorMayHandOutSuperAdmin(): void
    {
        $actor = $this->holder(PermissionCatalog::PERMISSION_GRANT, PermissionCatalog::USER_DELETE);

        $this->expectException(AclException::class);
        $this->ceiling->refuseRole($this->role(Role::SUPER_ADMIN), $actor);
    }

    public function testARoleCarryingAPermissionTheActorLacksIsRefused(): void
    {
        $actor = $this->holder(PermissionCatalog::USER_READ);
        $role = $this->role('ROLE_X', PermissionCatalog::USER_READ, PermissionCatalog::USER_DELETE);

        try {
            $this->ceiling->refuseRole($role, $actor);
            self::fail('Expected the ceiling to refuse.');
        } catch (AclException $e) {
            self::assertSame(ProblemKind::Forbidden, $e->kind());
            self::assertStringContainsString(PermissionCatalog::USER_DELETE, $e->getMessage());
        }
    }

    public function testARoleWhollyHeldByTheActorIsAllowed(): void
    {
        $actor = $this->holder(PermissionCatalog::USER_READ, PermissionCatalog::AUDIT_READ);

        $this->ceiling->refuseRole($this->role('ROLE_X', PermissionCatalog::USER_READ), $actor);

        $this->expectNotToPerformAssertions();
    }

    public function testAnAccountHoldingMoreThanTheActorIsRefused(): void
    {
        $actor = $this->holder(PermissionCatalog::USER_UPDATE);
        $target = $this->holder(PermissionCatalog::USER_UPDATE, PermissionCatalog::PERMISSION_GRANT);

        $this->expectException(AclException::class);
        $this->ceiling->refuseTarget($actor, $target);
    }

    public function testAnAccountHoldingASubsetOfTheActorsPermissionsIsAllowed(): void
    {
        $actor = $this->holder(PermissionCatalog::USER_UPDATE, PermissionCatalog::USER_READ);
        $target = $this->holder(PermissionCatalog::USER_READ);

        $this->ceiling->refuseTarget($actor, $target);

        $this->expectNotToPerformAssertions();
    }

    public function testASuperAdministratorTargetIsRefusedForEveryoneElse(): void
    {
        $actor = $this->holder(PermissionCatalog::USER_UPDATE);
        $target = $this->superAdmin();

        $this->expectException(AclException::class);
        $this->ceiling->refuseTarget($actor, $target);
    }

    public function testASuperAdministratorMayActOnAnotherSuperAdministrator(): void
    {
        $this->ceiling->refuseTarget($this->superAdmin(), $this->superAdmin());

        $this->expectNotToPerformAssertions();
    }

    private function superAdmin(): UuidV7
    {
        $userId = Uuid::v7();
        $this->subjects->define(new SubjectSet($userId, roleNames: [Role::SUPER_ADMIN]));

        return $userId;
    }

    /**
     * A user holding exactly these permissions, through a role of their own.
     */
    private function holder(string ...$permissions): UuidV7
    {
        $userId = Uuid::v7();
        $role = new Role('ROLE_'.bin2hex(random_bytes(4)), $this->clock->now());

        $this->roles->withRole($role, ...$permissions);
        $this->subjects->define(new SubjectSet($userId, roleIds: [$role->id()], roleNames: [$role->name()]));

        return $userId;
    }

    private function role(string $name, string ...$permissions): Role
    {
        $role = new Role($name, $this->clock->now());

        foreach ($permissions as $permission) {
            $role->grant(new Permission($permission, $this->clock->now()));
        }

        return $role;
    }
}
