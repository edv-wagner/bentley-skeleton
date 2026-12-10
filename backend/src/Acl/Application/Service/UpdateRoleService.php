<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Domain\AclException;
use App\Acl\Domain\Role;
use App\Acl\Domain\RoleRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Applies an administrator's edits to one role's description.
 *
 * The name is not editable, by design. Role names are load-bearing — they are constants in
 * code, they are the `roles` claim in every access token, and Symfony matches on them — so
 * renaming one would silently change who is who while every existing token still carries the
 * old value.
 *
 * Recorded with the administrator and the description before and after.
 */
final readonly class UpdateRoleService
{
    public function __construct(
        private RoleRepository $roles,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $roleId, ?string $description, Uuid $changedBy): Role
    {
        $role = $this->roles->findById($roleId);

        if (!$role instanceof Role) {
            throw AclException::noSuchRole($roleId->toRfc4122());
        }

        $before = $role->description();

        $role->describe($description);
        $this->em->flush();

        $this->audit->record(SecurityEventType::RoleAssigned, $changedBy, [
            'action' => 'update_role',
            'role' => $role->name(),
            'before' => ['description' => $before],
            'after' => ['description' => $role->description()],
        ]);

        return $role;
    }
}
