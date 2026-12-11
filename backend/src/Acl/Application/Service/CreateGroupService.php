<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserGroupRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Creates a named group.
 *
 * Recorded with the administrator who created it: a group is a route to roles, and the list of
 * groups that exist is part of the answer to "how could this person have got that access?".
 */
final readonly class CreateGroupService
{
    public function __construct(
        private UserGroupRepository $groups,
        private AuditFacade $audit,
        private Clock $clock,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(string $name, ?string $description, Uuid $createdBy): UserGroup
    {
        $name = trim($name);

        if ($this->groups->findByName($name) instanceof UserGroup) {
            throw AclException::groupNameTaken($name);
        }

        $group = new UserGroup($name, $this->clock->now(), $description);
        $this->groups->save($group);
        $this->em->flush();

        $this->audit->record(SecurityEventType::RoleAssigned, $createdBy, [
            'action' => 'create_group',
            'group' => $group->name(),
            'groupId' => $group->id()->toRfc4122(),
        ]);

        return $group;
    }
}
