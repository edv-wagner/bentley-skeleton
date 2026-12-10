<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Account\Application\AccountFacade;
use App\Acl\Domain\AclException;
use App\Acl\Domain\Role;
use App\Acl\Domain\RoleRepository;
use App\Acl\Domain\SubjectRepository;
use App\Acl\Domain\UserGroup;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Refuses a change that would leave the installation without an active super administrator.
 *
 * The bootstrap command refuses to create an administrator once any account exists, so the last
 * super administrator cannot be replaced from inside the application. Taking them away, by any
 * route, is therefore a lock-out that only a console on the host repairs. There are four routes:
 * revoking the role from the user, removing them from a group that carries it, deleting or
 * editing that group, and taking the account out of service (suspension, erasure).
 *
 * Each method is a pre-check, called BEFORE the change, and each asks the same question: of the
 * active accounts that hold ROLE_SUPER_ADMIN today, does at least one keep it afterwards?
 * "Holds" is the effective set, so a user who holds the role directly and through a group does
 * not lose it by losing one of the two.
 *
 * An installation that already has no active super administrator is not blocked from further
 * changes: the guard prevents the loss, it does not make a broken state permanent.
 */
final readonly class LastSuperAdminGuardService
{
    public function __construct(
        private RoleRepository $roles,
        private SubjectRepository $subjects,
        private AccountFacade $accounts,
    ) {
    }

    /**
     * The account is about to stop being able to sign in.
     */
    public function refuseDeactivating(Uuid $userId): void
    {
        $this->refuseIfNoneRemain([$userId]);
    }

    /**
     * The user's own assignment of this role is about to be removed.
     */
    public function refuseRevokingRole(Uuid $userId, Role $role): void
    {
        if (Role::SUPER_ADMIN !== $role->name() || !$this->holdsDirectly($userId)) {
            return;
        }

        if ($this->holdsThroughAnyGroup($userId, null)) {
            return;
        }

        $this->refuseIfNoneRemain([$userId]);
    }

    /**
     * These members are about to stop receiving what the group carries: the group is being
     * deleted, loses its roles, or they are being removed from it.
     *
     * @param list<Uuid> $members
     */
    public function refuseLosingGroup(UserGroup $group, array $members): void
    {
        if (!$this->carriesSuperAdmin($group)) {
            return;
        }

        $losing = array_values(array_filter(
            $members,
            fn (Uuid $member): bool => !$this->holdsDirectly($member) && !$this->holdsThroughAnyGroup($member, $group),
        ));

        $this->refuseIfNoneRemain($losing);
    }

    /**
     * @param list<Uuid> $losing accounts that will no longer count as super administrators
     */
    private function refuseIfNoneRemain(array $losing): void
    {
        $superAdmin = $this->roles->findByName(Role::SUPER_ADMIN);

        if (!$superAdmin instanceof Role || [] === $losing) {
            return;
        }

        $active = [];
        foreach ($this->subjects->userIdsWithRole($superAdmin) as $holder) {
            if ($this->accounts->canSignIn($holder)) {
                $active[$holder->toRfc4122()] = $holder;
            }
        }

        $leaving = [];
        foreach ($losing as $user) {
            $leaving[$user->toRfc4122()] = true;
        }

        $affected = array_intersect_key($active, $leaving);

        if ([] !== $affected && [] === array_diff_key($active, $leaving)) {
            throw AclException::wouldLeaveNoSuperAdministrator();
        }
    }

    private function holdsDirectly(Uuid $userId): bool
    {
        return array_any(
            $this->subjects->rolesOf($userId),
            static fn (Role $role): bool => Role::SUPER_ADMIN === $role->name(),
        );
    }

    /**
     * @param UserGroup|null $except a group that is going away and so does not count
     */
    private function holdsThroughAnyGroup(Uuid $userId, ?UserGroup $except): bool
    {
        return array_any(
            $this->subjects->groupsOf($userId),
            fn (UserGroup $group): bool => (!$except instanceof UserGroup || !$group->id()->equals($except->id()))
                && $this->carriesSuperAdmin($group),
        );
    }

    private function carriesSuperAdmin(UserGroup $group): bool
    {
        return array_any(
            $group->roles(),
            static fn (Role $role): bool => Role::SUPER_ADMIN === $role->name(),
        );
    }
}
