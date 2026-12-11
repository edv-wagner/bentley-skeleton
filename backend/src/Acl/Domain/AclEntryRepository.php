<?php

declare(strict_types=1);

namespace App\Acl\Domain;

use Symfony\Component\Uid\Uuid;

/**
 * Reads and writes access-control entries.
 *
 * The interface lives in Domain and the Doctrine implementation in Infrastructure, so the
 * resolver can be unit-tested against an in-memory list rather than a database — which is
 * what makes an exhaustive decision-matrix test cheap enough to actually write.
 */
interface AclEntryRepository
{
    /**
     * Every entry that could bear on one check, in one query.
     *
     * Deliberately one round trip rather than one per tier: a collection endpoint rendering
     * fifty rows would otherwise issue hundreds of queries. The tier logic is then applied in
     * memory by PermissionResolver, where it is also testable without a database.
     *
     * Class-level entries (resource_id IS NULL) are always included, for the checked object's
     * own class — they are the last tier of every check. An object-level entry is included when
     * it names one of the chain's objects by *that object's* class and id: an entry on a folder
     * is stored as (Folder, folderId), so matching ancestors under the child's class would never
     * find it.
     *
     * @param list<ResourceRef> $resourceChain the object plus its ACL ancestors, most specific first
     *
     * @return list<AclEntry>
     */
    public function findCandidates(
        SubjectSet $subjects,
        string $resourceClass,
        array $resourceChain,
        string $permissionName,
    ): array;

    /**
     * Resource classes for which this subject has ANY class-level entry for this permission.
     *
     * Used to build the advisory permission list the SPA hides controls with: without it,
     * "what may this user do in general?" has no answer, because a class-level grant is
     * meaningless until you know which class it is on.
     *
     * @return list<class-string>
     */
    public function findClassLevelResourceClasses(SubjectSet $subjects, string $permissionName): array;

    /**
     * One page of entries matching an administrator's filter, newest first.
     *
     * Separate from findCandidates: that one answers a permission check and is shaped for the
     * resolver's tier walk. This one answers "show me the grants", which needs ordering,
     * paging and filters the hot path must never pay for.
     *
     * @return list<AclEntry>
     */
    public function findPaginated(
        ?AclSubjectType $subjectType,
        ?Uuid $subjectId,
        ?string $resourceClass,
        int $offset,
        int $limit,
    ): array;

    /** The total findPaginated() would return unpaged, so a page count can be computed. */
    public function countFiltered(
        ?AclSubjectType $subjectType,
        ?Uuid $subjectId,
        ?string $resourceClass,
    ): int;

    public function save(AclEntry $entry): void;

    public function remove(AclEntry $entry): void;

    public function findById(Uuid $id): ?AclEntry;

    /**
     * @return list<AclEntry>
     */
    public function findForResource(string $resourceClass, ?Uuid $resourceId): array;
}
