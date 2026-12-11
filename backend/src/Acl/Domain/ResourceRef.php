<?php

declare(strict_types=1);

namespace App\Acl\Domain;

use Symfony\Component\Uid\Uuid;

/**
 * One object in a permission check, named the way an {@see AclEntry} names it: by class and id.
 *
 * An entry placed on a folder is stored as (Folder, folderId), not as (Note, folderId). When a
 * check walks from a note up through its ancestors, each step therefore has to carry its own
 * class, or an entry on an ancestor can never be matched.
 */
final readonly class ResourceRef
{
    /**
     * @param class-string|string $class
     */
    public function __construct(
        public string $class,
        public Uuid $id,
    ) {
    }

    public function matches(AclEntry $entry): bool
    {
        return $entry->resourceClass() === $this->class
            && $entry->resourceId() instanceof Uuid
            && $entry->resourceId()->equals($this->id);
    }
}
