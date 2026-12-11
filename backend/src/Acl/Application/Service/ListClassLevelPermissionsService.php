<?php

declare(strict_types=1);

namespace App\Acl\Application\Service;

use App\Acl\Application\PermissionResolver;
use App\Acl\Domain\AclEntryRepository;
use App\Acl\Domain\PermissionCatalog;
use App\Acl\Domain\SubjectRepository;
use App\Acl\Domain\SubjectSet;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Lists the permissions a user holds on every instance of a class.
 *
 * Deliberately CLASS-level only. Object-level grants are not enumerable — "may read this one
 * document" cannot be expressed as a permission name — and reporting the catalogue entry for it
 * would tell the UI the user may read every document of that type.
 *
 * Every entry comes from PermissionResolver (INV-19). The advisory list the SPA renders, the
 * administrative profile and the privilege ceiling all call this one place, so they cannot
 * drift apart.
 */
final readonly class ListClassLevelPermissionsService
{
    public function __construct(
        private PermissionResolver $resolver,
        private SubjectRepository $subjects,
        private AclEntryRepository $entries,
    ) {
    }

    /**
     * @return list<string>
     */
    public function __invoke(Uuid $userId): array
    {
        $subjects = $this->subjects->subjectSetFor($userId);
        $granted = [];

        foreach (PermissionCatalog::all() as $permission) {
            if ($this->holdsAtClassLevel($userId, $subjects, $permission)) {
                $granted[] = $permission;
            }
        }

        return $granted;
    }

    /**
     * Does this user hold the permission in general — by role, or by a class-level entry?
     *
     * Both halves are needed. Asking the resolver with a null resource answers only the role
     * question, because with no resource there is no class to look entries up by. A user
     * granted `audit.read` on every SecurityEvent would then be told they hold nothing, and
     * the UI would hide a control the server would happily allow.
     *
     * Each candidate class is resolved through the normal tier logic rather than treated as an
     * automatic yes, so a class-level DENY still refuses.
     */
    private function holdsAtClassLevel(Uuid $userId, SubjectSet $subjects, string $permission): bool
    {
        if ($this->resolver->isGranted($userId, $permission)) {
            return true;
        }

        return array_any($this->entries->findClassLevelResourceClasses($subjects, $permission), fn (string $resourceClass): bool => $this->resolver->isGranted($userId, $permission, $resourceClass));
    }
}
