<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserGroupRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Applies an administrator's edits to one group's descriptive fields.
 *
 * A group name may be corrected, unlike a role name: nothing in the code matches on it, and it
 * appears in no token.
 *
 * Recorded with the administrator and what the group looked like before and after: a rename is
 * how a group that grants access is made to look like one that does not.
 */
final readonly class UpdateGroupService
{
    public function __construct(
        private UserGroupRepository $groups,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $groupId, string $name, ?string $description, Uuid $changedBy): UserGroup
    {
        $group = $this->groups->findById($groupId);

        if (!$group instanceof UserGroup) {
            throw AclException::noSuchGroup();
        }

        $name = trim($name);
        $clash = $this->groups->findByName($name);

        if ($clash instanceof UserGroup && !$clash->id()->equals($group->id())) {
            throw AclException::groupNameTaken($name);
        }

        $before = ['name' => $group->name(), 'description' => $group->description()];

        $group->rename($name);
        $group->describe($description);
        $this->em->flush();

        $this->audit->record(SecurityEventType::RoleAssigned, $changedBy, [
            'action' => 'update_group',
            'group' => $group->name(),
            'groupId' => $group->id()->toRfc4122(),
            'before' => $before,
            'after' => ['name' => $group->name(), 'description' => $group->description()],
        ]);

        return $group;
    }
}
