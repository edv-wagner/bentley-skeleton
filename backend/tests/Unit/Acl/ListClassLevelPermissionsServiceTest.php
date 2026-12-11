<?php

declare(strict_types=1);

namespace App\Tests\Unit\Acl;

use App\Acl\Application\AclCache;
use App\Acl\Application\PermissionResolver;
use App\Acl\Application\Service\ListClassLevelPermissionsService;
use App\Acl\Domain\AclEffect;
use App\Acl\Domain\AclEntry;
use App\Acl\Domain\AclSubjectType;
use App\Acl\Domain\Permission;
use App\Acl\Domain\PermissionCatalog;
use App\Acl\Domain\Role;
use App\Acl\Domain\SubjectSet;
use App\Tests\Unit\Acl\Double\FixedClock;
use App\Tests\Unit\Acl\Double\InMemoryAclEntryRepository;
use App\Tests\Unit\Acl\Double\Note;
use App\Tests\Unit\Acl\Double\StubAclVersionProvider;
use App\Tests\Unit\Acl\Double\StubRoleRepository;
use App\Tests\Unit\Acl\Double\StubSubjectRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ListClassLevelPermissionsService::class)]
final class ListClassLevelPermissionsServiceTest extends TestCase
{
    private InMemoryAclEntryRepository $entries;
    private StubRoleRepository $roles;
    private StubSubjectRepository $subjects;
    private FixedClock $clock;
    private ListClassLevelPermissionsService $list;

    protected function setUp(): void
    {
        $this->entries = new InMemoryAclEntryRepository();
        $this->roles = new StubRoleRepository();
        $this->subjects = new StubSubjectRepository();
        $this->clock = new FixedClock();

        $resolver = new PermissionResolver(
            $this->entries,
            $this->roles,
            $this->subjects,
            $this->clock,
            new AclCache(new ArrayAdapter(), new StubAclVersionProvider(), $this->clock),
        );

        $this->list = new ListClassLevelPermissionsService($resolver, $this->subjects, $this->entries);
    }

    public function testItListsWhatARoleCarries(): void
    {
        $userId = Uuid::v7();
        $role = new Role('ROLE_X', $this->clock->now());
        $this->roles->withRole($role, PermissionCatalog::USER_READ);
        $this->subjects->define(new SubjectSet($userId, roleIds: [$role->id()], roleNames: [$role->name()]));

        self::assertSame([PermissionCatalog::USER_READ], ($this->list)($userId));
    }

    public function testItListsAClassLevelGrantButNotAnObjectLevelOne(): void
    {
        $userId = Uuid::v7();
        $this->subjects->define(new SubjectSet($userId));

        $this->entries->add($this->entry($userId, PermissionCatalog::AUDIT_READ, null));
        $this->entries->add($this->entry($userId, PermissionCatalog::USER_READ, Uuid::v7()));

        self::assertSame([PermissionCatalog::AUDIT_READ], ($this->list)($userId));
    }

    public function testARoleGrantStillCountsWhenAClassLevelDenyExistsForAnotherClass(): void
    {
        $userId = Uuid::v7();
        $role = new Role('ROLE_X', $this->clock->now());
        $this->roles->withRole($role, PermissionCatalog::USER_READ);
        $this->subjects->define(new SubjectSet($userId, roleIds: [$role->id()], roleNames: [$role->name()]));
        $this->entries->add($this->entry($userId, PermissionCatalog::USER_READ, null, AclEffect::Deny));

        // The role question alone answers yes, and that is what "held in general" means here.
        self::assertContains(PermissionCatalog::USER_READ, ($this->list)($userId));
    }

    private function entry(Uuid $userId, string $permission, ?Uuid $resourceId, AclEffect $effect = AclEffect::Allow): AclEntry
    {
        return new AclEntry(
            AclSubjectType::User,
            $userId,
            Note::class,
            $resourceId,
            new Permission($permission, $this->clock->now()),
            $effect,
            $this->clock->now(),
        );
    }
}
