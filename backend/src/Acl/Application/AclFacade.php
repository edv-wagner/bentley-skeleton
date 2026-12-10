<?php

declare(strict_types=1);

namespace App\Acl\Application;

use App\Acl\Application\Service\AssignDefaultRoleService;
use App\Acl\Application\Service\AssignRoleService;
use App\Acl\Application\Service\LastSuperAdminGuardService;
use App\Acl\Application\Service\ListClassLevelPermissionsService;
use App\Acl\Application\Service\PrivilegeCeilingService;
use App\Acl\Domain\Role;
use App\Acl\Domain\SubjectRepository;
use App\Acl\Domain\UserGroup;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Exposes the Acl context to other contexts as a single narrow surface.
 *
 * The Acl context's front door.
 *
 * Every other context calls the ACL through this and nothing else (INV-02). The value is not
 * indirection for its own sake — it is that `grep -rn AclFacade src/` lists every place in
 * the codebase that depends on authorization. Without it, that question has no cheap answer,
 * and the first "just this once" import into Acl's internals never gets reviewed.
 *
 * Kept deliberately narrow: reading decisions, reading subject membership, and the one
 * write below. Granting and revoking permissions goes through the admin services, which also
 * have to write audit events.
 */
final readonly class AclFacade
{
    public function __construct(
        private PermissionResolver $resolver,
        private SubjectRepository $subjects,
        private ListClassLevelPermissionsService $classLevelPermissions,
        private PrivilegeCeilingService $privilegeCeiling,
        private LastSuperAdminGuardService $lastSuperAdminGuard,
        private AssignDefaultRoleService $assignDefaultRole,
        private AssignRoleService $assignRole,
        private AclQueryFilter $queryFilter,
    ) {
    }

    /**
     * Give a newly registered user the baseline role.
     *
     * The one write on this facade, and it is here because the alternative is worse: either
     * Account reaches into Acl's tables to assign a role — which is the coupling INV-02
     * exists to prevent — or a user registers with no grants at all and cannot read their own
     * profile. Acl decides what "default" means; Account only says "this person is new".
     */
    public function assignDefaultRole(Uuid $userId): void
    {
        ($this->assignDefaultRole)($userId);
    }

    /**
     * Make this user an administrator.
     *
     * The second write on this facade, for exactly one caller: bootstrapping the first
     * administrator, where no administrator exists yet to do it through the admin API. Named
     * for the intent rather than taking a role name, so that no other context can use the
     * facade to grant itself an arbitrary role.
     */
    public function makeAdministrator(Uuid $userId, Uuid $grantedBy): void
    {
        $this->assignRole->makeFirstAdministrator($userId, $grantedBy);
    }

    /**
     * @param object|class-string|null $resource see PermissionResolver::isGranted()
     */
    public function isGranted(Uuid $userId, string $permission, object|string|null $resource = null): bool
    {
        return $this->resolver->isGranted($userId, $permission, $resource);
    }

    /**
     * Symfony role names for this user, direct and inherited through groups.
     *
     * Used when minting an access token. Note what is NOT here: the permission list. Roles go
     * in the JWT, permissions never do (ADR-0011) — that is what makes a revoked grant take
     * effect on the next request instead of when the token expires.
     *
     * @return list<string>
     */
    public function roleNamesOf(Uuid $userId): array
    {
        return $this->subjects->subjectSetFor($userId)->roleNames;
    }

    /**
     * Class-level permissions this user holds, for the SPA to hide controls with.
     *
     * Deliberately CLASS-level only; see ListClassLevelPermissionsService. The result is
     * advisory in any case (INV-16); the server re-checks every request.
     *
     * Lives here rather than in the caller because enumerating the catalogue means reading
     * PermissionCatalog, which is Acl's own vocabulary and not something another context may
     * import (INV-02).
     *
     * @return list<string>
     */
    public function classLevelPermissionsOf(Uuid $userId): array
    {
        return ($this->classLevelPermissions)($userId);
    }

    /**
     * Refuse when the target holds more than the actor does.
     *
     * The escalation ceiling for single-account administration: an actor with a delegated
     * `user.update` or `user.delete` may act only on accounts whose privileges they hold
     * themselves (ADR-0047). Throws a Forbidden domain problem; returns normally otherwise.
     */
    public function refuseActingOn(Uuid $actorId, Uuid $targetId): void
    {
        $this->privilegeCeiling->refuseTarget($actorId, $targetId);
    }

    /**
     * Refuse when taking this account out of service would leave no active super administrator.
     *
     * Call before suspending or erasing an account. A no-op for accounts that are not super
     * administrators.
     */
    public function refuseDeactivatingLastSuperAdmin(Uuid $userId): void
    {
        $this->lastSuperAdminGuard->refuseDeactivating($userId);
    }

    /**
     * Narrow a collection query to what one caller may see.
     *
     * On the facade because a list endpoint's service lives in another context, and this is
     * that context's only legal door (INV-02). Callers pass their own QueryBuilder and get it
     * back modified in place.
     *
     * Build the count query by cloning AFTER this call, never before: a total computed over a
     * different predicate than the rows is how "1-25 of 348" ends up showing four rows.
     */
    public function filterToVisible(QueryBuilder $qb, string $alias, string $permission, Uuid $userId): void
    {
        $this->queryFilter->apply($qb, $alias, $permission, $userId);
    }

    /**
     * Names of the roles assigned DIRECTLY to this user, for another context to display.
     *
     * Names rather than Role objects, because a Role is Acl's own entity and handing it across
     * a context boundary is exactly what INV-02 forbids — rolesOf() below returns entities and
     * is therefore only callable from inside Acl.
     *
     * Direct, not effective: a role inherited through a group cannot be revoked from the user,
     * so a screen that offered it as a checkbox would present a control that does nothing.
     * Use roleNamesOf() for the effective set.
     *
     * @return list<string>
     */
    public function directRoleNamesOf(Uuid $userId): array
    {
        return array_map(static fn (Role $r): string => $r->name(), $this->subjects->rolesOf($userId));
    }

    /**
     * Names of the groups this user belongs to.
     *
     * @return list<string>
     */
    public function groupNamesOf(Uuid $userId): array
    {
        return array_map(static fn (UserGroup $g): string => $g->name(), $this->subjects->groupsOf($userId));
    }
}
