<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\Role;
use App\Acl\Domain\RoleRepository;
use App\Acl\Domain\SubjectRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Gives a user a role.
 *
 * Guarded by `permission.grant` rather than `user.update`, which looks inconsistent with the
 * resource being modified until you notice what assigning a role actually is: attaching
 * ROLE_SUPER_ADMIN to somebody is the highest-privilege write in the system, and it has nothing
 * to do with editing their profile. Someone who may correct an email address should not thereby
 * be able to make anyone an administrator.
 *
 * `permission.grant` is not a synonym for ROLE_SUPER_ADMIN either: the actor may only hand out
 * a role whose every permission they hold themselves, and only a super administrator may hand
 * out ROLE_SUPER_ADMIN (ADR-0047). The one route around that is the installer, which has no
 * administrator to ask: makeFirstAdministrator().
 */
final readonly class AssignRoleService
{
    public function __construct(
        private RoleRepository $roles,
        private SubjectRepository $subjects,
        private PrivilegeCeilingService $ceiling,
        private InvalidateAclCachesService $invalidate,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, string $roleName, Uuid $grantedBy): Role
    {
        $role = $this->roles->findByName($roleName);

        if (!$role instanceof Role) {
            throw AclException::noSuchRole($roleName);
        }

        $this->ceiling->refuseRole($role, $grantedBy);

        return $this->apply($userId, $role, $grantedBy);
    }

    /**
     * Make the very first administrator, with no caller who already holds the role.
     *
     * Skips the ceiling because there is nobody to hold it. Reachable only through
     * AclFacade::makeAdministrator, whose one caller is guarded by "no account exists yet".
     */
    public function makeFirstAdministrator(Uuid $userId, Uuid $grantedBy): Role
    {
        $role = $this->roles->findByName(Role::SUPER_ADMIN);

        if (!$role instanceof Role) {
            throw AclException::noSuchRole(Role::SUPER_ADMIN);
        }

        return $this->apply($userId, $role, $grantedBy);
    }

    private function apply(Uuid $userId, Role $role, Uuid $grantedBy): Role
    {
        $this->subjects->assignRole($userId, $role);
        $this->em->flush();

        // Before the response is built, not after: the caller may read the result back in this
        // same request, and the memoised pre-grant answer would still be sitting there.
        $this->invalidate->forUsers([$userId]);

        $this->audit->record(SecurityEventType::RoleAssigned, $grantedBy, [
            'subjectId' => $userId->toRfc4122(),
            'role' => $role->name(),
        ]);

        return $role;
    }
}
