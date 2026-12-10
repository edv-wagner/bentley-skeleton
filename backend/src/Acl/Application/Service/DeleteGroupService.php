<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\Role;
use App\Acl\Domain\SubjectRepository;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserGroupRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Removes a group that no longer applies.
 *
 * Members lose everything the group carried. They are read BEFORE the row goes, because afterwards
 * `group_membership` has cascaded and the member list is unrecoverable, and their caches are
 * invalidated AFTER it has committed: a bump that commits first lets a request that lands before
 * the delete compute its answer from the group that still exists, and cache it under the new
 * version, where nothing will ever bump it again (ADR-0049).
 *
 * A group that carries ROLE_SUPER_ADMIN is deleted only by a super administrator, and never when
 * its members are the last active ones (ADR-0047).
 */
final readonly class DeleteGroupService
{
    public function __construct(
        private UserGroupRepository $groups,
        private SubjectRepository $subjects,
        private PrivilegeCeilingService $ceiling,
        private LastSuperAdminGuardService $lastSuperAdmin,
        private InvalidateAclCachesService $invalidate,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $groupId, Uuid $deletedBy): string
    {
        // One transaction: the last-super-administrator check holds a lock until it ends, so the
        // check and the delete it permits cannot interleave with another one (ADR-0049).
        return Atomically::run($this->em, fn (): string => $this->delete($groupId, $deletedBy));
    }

    private function delete(Uuid $groupId, Uuid $deletedBy): string
    {
        $group = $this->groups->findById($groupId);

        if (!$group instanceof UserGroup) {
            throw AclException::noSuchGroup();
        }

        // Only ROLE_SUPER_ADMIN is gated here. Ordinary roles on a group are covered by the
        // permission that guards this endpoint; the super-admin role is the one whose loss is
        // not recoverable inside the application.
        foreach ($group->roles() as $role) {
            if (Role::SUPER_ADMIN === $role->name()) {
                $this->ceiling->refuseRole($role, $deletedBy);
            }
        }

        $members = $this->subjects->memberIdsOf($group);

        $this->lastSuperAdmin->refuseLosingGroup($group, $members);

        $name = $group->name();

        $this->groups->remove($group);
        $this->em->flush();

        $this->invalidate->forUsers($members);

        $this->audit->record(SecurityEventType::PermissionRevoked, $deletedBy, [
            'action' => 'delete_group',
            'group' => $name,
        ]);

        return $name;
    }
}
