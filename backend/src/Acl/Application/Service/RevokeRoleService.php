<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\Role;
use App\Acl\Domain\RoleRepository;
use App\Acl\Domain\SubjectRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Takes a role away from a user.
 *
 * The half of role assignment that has to work, because it is the security-relevant one. A
 * grant that fails to apply is an inconvenience; a revocation that fails to apply is the
 * access someone was supposed to lose, and it fails silently — which is why the cache
 * invalidation below is not optional (ADR-0011, ADR-0021).
 *
 * Revoking is bounded like granting (ADR-0047): only someone who holds everything the role
 * carries may take it away, ROLE_SUPER_ADMIN only by a super administrator, and never from the
 * last active one.
 */
final readonly class RevokeRoleService
{
    public function __construct(
        private RoleRepository $roles,
        private SubjectRepository $subjects,
        private PrivilegeCeilingService $ceiling,
        private LastSuperAdminGuardService $lastSuperAdmin,
        private InvalidateAclCachesService $invalidate,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, string $roleName, Uuid $revokedBy): Role
    {
        // One transaction: the last-super-administrator check holds a lock until it ends, so the
        // check and the revocation it permits cannot interleave with another one (ADR-0049).
        return Atomically::run($this->em, function () use ($userId, $roleName, $revokedBy): Role {
            $role = $this->roles->findByName($roleName);

            if (!$role instanceof Role) {
                throw AclException::noSuchRole($roleName);
            }

            $this->ceiling->refuseRole($role, $revokedBy);
            $this->lastSuperAdmin->refuseRevokingRole($userId, $role);

            // Idempotent: revoking a role the user never held is not an error, it is a request for
            // a state that already holds.
            $this->subjects->revokeRole($userId, $role);
            $this->em->flush();

            $this->invalidate->forUsers([$userId]);

            $this->audit->record(SecurityEventType::RoleRevoked, $revokedBy, [
                'subjectId' => $userId->toRfc4122(),
                'role' => $role->name(),
            ]);

            return $role;
        });
    }
}
