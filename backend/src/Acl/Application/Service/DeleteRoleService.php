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
 * @responsibility Removes a role that is safe to delete.
 *
 * Note the order: the holders are collected BEFORE the delete and their caches invalidated AFTER
 * it. `user_role` cascades on delete, so afterwards there is no way to discover who was affected.
 * But a version bump that commits before the delete lets a request that lands in between compute
 * its answer from the role that still exists and cache it under the new version, where nothing
 * will ever bump it again: the holder would keep the deleted role's permissions for the life of
 * the cache (ADR-0049).
 */
final readonly class DeleteRoleService
{
    public function __construct(
        private RoleRepository $roles,
        private SubjectRepository $subjects,
        private InvalidateAclCachesService $invalidate,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $roleId, Uuid $deletedBy): string
    {
        $role = $this->roles->findById($roleId);

        if (!$role instanceof Role) {
            throw AclException::noSuchRole($roleId->toRfc4122());
        }

        if (\in_array($role->name(), [Role::SUPER_ADMIN, Role::DEFAULT_USER], true)) {
            throw AclException::roleIsBaseline($role->name());
        }

        $name = $role->name();

        // Before the delete, while the holders are still discoverable.
        $holders = $this->subjects->userIdsWithRole($role);

        $this->roles->remove($role);
        $this->em->flush();

        // After it: nothing may be decided under the new version from the old state.
        $this->invalidate->forUsers($holders);

        $this->audit->record(SecurityEventType::RoleRevoked, $deletedBy, [
            'action' => 'delete_role',
            'role' => $name,
        ]);

        return $name;
    }
}
