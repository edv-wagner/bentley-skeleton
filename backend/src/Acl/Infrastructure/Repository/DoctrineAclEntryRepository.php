<?php

declare(strict_types=1);

namespace App\Acl\Infrastructure\Repository;

use App\Acl\Domain\AclEntry;
use App\Acl\Domain\AclEntryRepository;
use App\Acl\Domain\AclSubjectType;
use App\Acl\Domain\SubjectSet;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAclEntryRepository implements AclEntryRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function findCandidates(
        SubjectSet $subjects,
        string $resourceClass,
        array $resourceChain,
        string $permissionName,
    ): array {
        $qb = $this->em->createQueryBuilder()
            ->select('e', 'p')
            ->from(AclEntry::class, 'e')
            ->join('e.permission', 'p')
            ->where('p.name = :permission')
            ->setParameter('permission', $permissionName);

        // Class-level entries (resource_id IS NULL) are always in scope, for the checked class
        // only: they are the last tier of every check, whether or not a specific object was
        // named. An ancestor's entry names the ancestor's own class, so each chain element is
        // matched as a (class, id) pair of its own rather than under the child's class.
        $scopes = ['(e.resourceClass = :resourceClass AND e.resourceId IS NULL)'];
        $qb->setParameter('resourceClass', $resourceClass);

        foreach ($resourceChain as $index => $ref) {
            $scopes[] = \sprintf('(e.resourceClass = :rc%d AND e.resourceId = :ri%d)', $index, $index);
            $qb->setParameter('rc'.$index, $ref->class);
            $qb->setParameter('ri'.$index, $ref->id->toRfc4122());
        }

        $qb->andWhere('('.implode(' OR ', $scopes).')');

        $this->constrainToSubjects($qb, $subjects);

        /** @var list<AclEntry> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    public function findClassLevelResourceClasses(SubjectSet $subjects, string $permissionName): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('DISTINCT e.resourceClass')
            ->from(AclEntry::class, 'e')
            ->join('e.permission', 'p')
            ->where('p.name = :permission')
            ->andWhere('e.resourceId IS NULL')
            ->setParameter('permission', $permissionName);

        $this->constrainToSubjects($qb, $subjects);

        /** @var list<array{resourceClass: string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        /** @var list<class-string> $classes */
        $classes = array_values(array_filter(
            array_column($rows, 'resourceClass'),
            class_exists(...),
        ));

        return $classes;
    }

    public function save(AclEntry $entry): void
    {
        $this->em->persist($entry);
    }

    public function remove(AclEntry $entry): void
    {
        $this->em->remove($entry);
    }

    public function findById(Uuid $id): ?AclEntry
    {
        return $this->em->find(AclEntry::class, $id);
    }

    public function findPaginated(
        ?AclSubjectType $subjectType,
        ?Uuid $subjectId,
        ?string $resourceClass,
        int $offset,
        int $limit,
    ): array {
        $qb = $this->em->createQueryBuilder()
            ->select('e', 'p')
            ->from(AclEntry::class, 'e')
            ->join('e.permission', 'p')
            ->orderBy('e.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit);

        $this->applyAdminFilters($qb, $subjectType, $subjectId, $resourceClass);

        /** @var list<AclEntry> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    public function countFiltered(
        ?AclSubjectType $subjectType,
        ?Uuid $subjectId,
        ?string $resourceClass,
    ): int {
        $qb = $this->em->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(AclEntry::class, 'e')
            ->join('e.permission', 'p');

        $this->applyAdminFilters($qb, $subjectType, $subjectId, $resourceClass);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function findForResource(string $resourceClass, ?Uuid $resourceId): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('e', 'p')
            ->from(AclEntry::class, 'e')
            ->join('e.permission', 'p')
            ->where('e.resourceClass = :resourceClass')
            ->setParameter('resourceClass', $resourceClass)
            ->orderBy('e.createdAt', 'DESC');

        if (!$resourceId instanceof Uuid) {
            $qb->andWhere('e.resourceId IS NULL');
        } else {
            $qb->andWhere('e.resourceId = :resourceId')->setParameter('resourceId', $resourceId->toRfc4122());
        }

        /** @var list<AclEntry> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * The filter clauses, in one place.
     *
     * findPaginated() and countFiltered() must agree exactly: a total computed over a
     * different WHERE than the rows produces a pager that promises pages which come back
     * empty.
     */
    private function applyAdminFilters(
        QueryBuilder $qb,
        ?AclSubjectType $subjectType,
        ?Uuid $subjectId,
        ?string $resourceClass,
    ): void {
        if ($subjectType instanceof AclSubjectType) {
            $qb->andWhere('e.subjectType = :subjectType')->setParameter('subjectType', $subjectType->value);
        }

        if ($subjectId instanceof Uuid) {
            $qb->andWhere('e.subjectId = :subjectId')->setParameter('subjectId', $subjectId->toRfc4122());
        }

        if (null !== $resourceClass) {
            $qb->andWhere('e.resourceClass = :filterResourceClass')->setParameter('filterResourceClass', $resourceClass);
        }
    }

    /**
     * Restrict to entries whose (subject_type, subject_id) is one this caller actually is.
     *
     * Typed pairs rather than a bare id list: subject ids are UUIDs drawn from three
     * different tables, and matching on the id alone would let a group grant apply to a user
     * that happened to share the value. Vanishingly unlikely, and free to rule out.
     */
    private function constrainToSubjects(QueryBuilder $qb, SubjectSet $subjects): void
    {
        $clauses = [];

        foreach ($subjects->pairs() as $index => [$type, $id]) {
            $clauses[] = \sprintf('(e.subjectType = :st%d AND e.subjectId = :si%d)', $index, $index);
            $qb->setParameter('st'.$index, $type->value);
            $qb->setParameter('si'.$index, $id->toRfc4122());
        }

        $qb->andWhere('('.implode(' OR ', $clauses).')');
    }
}
