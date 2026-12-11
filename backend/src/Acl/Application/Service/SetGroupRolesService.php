<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\Role;
use App\Acl\Domain\RoleRepository;
use App\Acl\Domain\SubjectRepository;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserGroupRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Replaces the set of roles carried by one group.
 *
 * Carries the same escalation ceiling as SetRolePermissionsService, for the same reason: every
 * member inherits whatever is attached here, so a caller who could attach ROLE_SUPER_ADMIN to
 * a group they belong to would be promoting themselves by a different route. The ceiling is
 * PrivilegeCeilingService, shared with the other routes to the same privilege (ADR-0047).
 *
 * Taking ROLE_SUPER_ADMIN OFF a group is the same act in reverse: it needs a super administrator,
 * and it may not strip the last active one.
 */
final readonly class SetGroupRolesService
{
    public function __construct(
        private UserGroupRepository $groups,
        private RoleRepository $roles,
        private SubjectRepository $subjects,
        private PrivilegeCeilingService $ceiling,
        private LastSuperAdminGuardService $lastSuperAdmin,
        private InvalidateAclCachesService $invalidate,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<string> $roleNames
     */
    public function __invoke(Uuid $groupId, array $roleNames, Uuid $changedBy): UserGroup
    {
        // One transaction: the last-super-administrator check holds a lock until it ends, so the
        // check and the change it permits cannot interleave with another one (ADR-0049).
        return Atomically::run($this->em, fn (): UserGroup => $this->change($groupId, $roleNames, $changedBy));
    }

    /**
     * @param list<string> $roleNames
     */
    private function change(Uuid $groupId, array $roleNames, Uuid $changedBy): UserGroup
    {
        $group = $this->groups->findById($groupId);

        if (!$group instanceof UserGroup) {
            throw AclException::noSuchGroup();
        }

        $wanted = [];
        foreach (array_unique($roleNames) as $name) {
            $role = $this->roles->findByName($name);

            if (!$role instanceof Role) {
                throw AclException::noSuchRole($name);
            }

            $this->ceiling->refuseRole($role, $changedBy);
            $wanted[] = $role;
        }

        $this->refuseDroppingSuperAdmin($group, $wanted, $changedBy);

        // Invalidate against the membership as it stands now, before the roles change: the
        // people affected are the current members either way.
        foreach ($group->roles() as $existing) {
            $group->revokeRole($existing);
        }

        foreach ($wanted as $role) {
            $group->assignRole($role);
        }

        $this->em->flush();
        $this->invalidate->forGroup($group);

        $this->audit->record(SecurityEventType::RoleAssigned, $changedBy, [
            'action' => 'set_group_roles',
            'group' => $group->name(),
            'roles' => array_values($roleNames),
        ]);

        return $group;
    }

    /**
     * @param list<Role> $wanted
     */
    private function refuseDroppingSuperAdmin(UserGroup $group, array $wanted, Uuid $changedBy): void
    {
        $kept = array_map(static fn (Role $role): string => $role->name(), $wanted);

        foreach ($group->roles() as $existing) {
            if (Role::SUPER_ADMIN !== $existing->name() || \in_array(Role::SUPER_ADMIN, $kept, true)) {
                continue;
            }

            $this->ceiling->refuseRole($existing, $changedBy);
            $this->lastSuperAdmin->refuseLosingGroup($group, $this->subjects->memberIdsOf($group));
        }
    }
}
