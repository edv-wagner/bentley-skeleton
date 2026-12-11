<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Account\Application\AccountFacade;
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
 * @responsibility Replaces the membership list of one group.
 *
 * Both the people joining and the people leaving have to be invalidated. Only invalidating the
 * new list would leave everyone removed still holding, in cache, the access the group gave
 * them — a revocation that silently did not happen, which is the failure mode ADR-0021 exists
 * to prevent.
 *
 * Membership is a route to every role the group carries, so it is bounded like any other grant
 * (ADR-0047): whoever adds a member must hold everything the group's roles carry, and
 * ROLE_SUPER_ADMIN only moves in or out by a super administrator, never taking the last active
 * one away. Without that, `group.update` is a way to make yourself an administrator.
 */
final readonly class SetGroupMembersService
{
    public function __construct(
        private UserGroupRepository $groups,
        private SubjectRepository $subjects,
        private AccountFacade $accounts,
        private PrivilegeCeilingService $ceiling,
        private LastSuperAdminGuardService $lastSuperAdmin,
        private InvalidateAclCachesService $invalidate,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<string> $userIds
     */
    public function __invoke(Uuid $groupId, array $userIds, Uuid $changedBy): UserGroup
    {
        // One transaction: the last-super-administrator check holds a lock until it ends, so the
        // check and the change it permits cannot interleave with another one (ADR-0049).
        return Atomically::run($this->em, fn (): UserGroup => $this->change($groupId, $userIds, $changedBy));
    }

    /**
     * @param list<string> $userIds
     */
    private function change(Uuid $groupId, array $userIds, Uuid $changedBy): UserGroup
    {
        $group = $this->groups->findById($groupId);

        if (!$group instanceof UserGroup) {
            throw AclException::noSuchGroup();
        }

        $wanted = $this->resolve($userIds);
        $current = $this->currentMembers($group);

        $joining = array_diff_key($wanted, $current);
        $leaving = array_diff_key($current, $wanted);

        $this->refuseBeyondTheCeiling($group, $joining, $leaving, $changedBy);

        $this->apply($group, $current, $wanted);
        $this->em->flush();

        // The union: everyone who joined, everyone who left, everyone who stayed. Invalidating
        // only the new list would leave everyone removed still holding, in cache, the access
        // the group gave them — a revocation that silently did not happen.
        $this->invalidate->forUsers(array_values($current + $wanted));

        $this->audit->record(SecurityEventType::RoleAssigned, $changedBy, [
            'action' => 'set_group_members',
            'group' => $group->name(),
            'memberCount' => \count($wanted),
            'added' => array_keys($joining),
            'removed' => array_keys($leaving),
        ]);

        return $group;
    }

    /**
     * @param array<string, Uuid> $joining
     * @param array<string, Uuid> $leaving
     */
    private function refuseBeyondTheCeiling(UserGroup $group, array $joining, array $leaving, Uuid $changedBy): void
    {
        foreach ($group->roles() as $role) {
            // Newcomers receive the whole role; leavers lose it, which only matters here for
            // the one role whose loss cannot be repaired from inside the application.
            if ([] !== $joining || (Role::SUPER_ADMIN === $role->name() && [] !== $leaving)) {
                $this->ceiling->refuseRole($role, $changedBy);
            }
        }

        $this->lastSuperAdmin->refuseLosingGroup($group, array_values($leaving));
    }

    /**
     * @param list<string> $userIds
     *
     * @return array<string, Uuid> keyed by canonical id, so the diff below is a key comparison
     */
    private function resolve(array $userIds): array
    {
        $wanted = [];

        foreach (array_unique($userIds) as $id) {
            $userId = Uuid::fromString($id);

            if (!$this->accounts->exists($userId)) {
                throw AclException::noSuchMember($id);
            }

            $wanted[$userId->toRfc4122()] = $userId;
        }

        return $wanted;
    }

    /** @return array<string, Uuid> */
    private function currentMembers(UserGroup $group): array
    {
        $current = [];

        foreach ($this->subjects->memberIdsOf($group) as $memberId) {
            $current[$memberId->toRfc4122()] = $memberId;
        }

        return $current;
    }

    /**
     * @param array<string, Uuid> $current
     * @param array<string, Uuid> $wanted
     */
    private function apply(UserGroup $group, array $current, array $wanted): void
    {
        foreach (array_diff_key($current, $wanted) as $memberId) {
            $this->subjects->removeFromGroup($memberId, $group);
        }

        foreach (array_diff_key($wanted, $current) as $memberId) {
            $this->subjects->addToGroup($memberId, $group);
        }
    }
}
