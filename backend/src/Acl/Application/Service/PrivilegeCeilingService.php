<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Application\PermissionResolver;
use App\Acl\Domain\AclException;
use App\Acl\Domain\Permission;
use App\Acl\Domain\Role;
use App\Acl\Domain\SubjectRepository;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Decides whether an actor holds every privilege that a target role or account carries.
 *
 * The escalation ceiling (ADR-0047), in one place. A delegated permission such as
 * `group.update`, `user.update` or `permission.revoke` is a licence to touch one kind of
 * object, not a licence to touch objects that carry more than the holder does. Without a
 * ceiling each such permission is silently equivalent to ROLE_SUPER_ADMIN: reach a more
 * privileged role or account, and you can become it.
 *
 * Two rules, applied to everything the actor might attach, detach or act on:
 *
 *  - ROLE_SUPER_ADMIN is conferred, removed or acted on only by a super administrator. It has
 *    no permission list to compare, so the comparison below cannot express it.
 *  - Anything else must be wholly held by the actor: every permission the role carries, and
 *    every class-level permission the target account holds.
 *
 * A super administrator holds everything by definition and is never obstructed. Methods throw
 * AclException and return nothing, so a caller cannot forget to look at the answer.
 */
final readonly class PrivilegeCeilingService
{
    public function __construct(
        private PermissionResolver $resolver,
        private SubjectRepository $subjects,
        private ListClassLevelPermissionsService $classLevelPermissions,
    ) {
    }

    /**
     * A role may only be attached to, or detached from, a holder by someone who holds all of it.
     */
    public function refuseRole(Role $role, Uuid $actorId): void
    {
        if ($this->isSuperAdmin($actorId)) {
            return;
        }

        if (Role::SUPER_ADMIN === $role->name()) {
            throw AclException::onlyASuperAdministratorMay(\sprintf('change who holds %s', Role::SUPER_ADMIN));
        }

        $this->refusePermissions($role->permissions(), $actorId);
    }

    /**
     * @param list<Permission> $permissions
     */
    public function refusePermissions(array $permissions, Uuid $actorId): void
    {
        foreach ($permissions as $permission) {
            // isGranted with no resource answers the RBAC question, which is the right one:
            // "may this caller do it in general?" A super admin short-circuits to true, so the
            // ceiling never obstructs the person who could bypass it anyway.
            if (!$this->resolver->isGranted($actorId, $permission->name())) {
                throw AclException::cannotGrantWhatYouDoNotHold($permission->name());
            }
        }
    }

    /**
     * An account may only be administered by someone who holds everything it holds.
     *
     * Compares class-level permission sets, the same set the administrative profile shows, so
     * what an administrator sees on the screen is what the ceiling weighs.
     */
    public function refuseTarget(Uuid $actorId, Uuid $targetId): void
    {
        if ($actorId->equals($targetId) || $this->isSuperAdmin($actorId)) {
            return;
        }

        if ($this->isSuperAdmin($targetId)) {
            throw AclException::targetHoldsMoreThanYou();
        }

        $held = ($this->classLevelPermissions)($actorId);

        foreach (($this->classLevelPermissions)($targetId) as $permission) {
            if (!\in_array($permission, $held, true)) {
                throw AclException::targetHoldsMoreThanYou();
            }
        }
    }

    private function isSuperAdmin(Uuid $userId): bool
    {
        return $this->subjects->subjectSetFor($userId)->isSuperAdmin();
    }
}
