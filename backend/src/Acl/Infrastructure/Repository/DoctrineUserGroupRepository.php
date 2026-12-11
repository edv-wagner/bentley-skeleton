<?php

declare(strict_types=1);

namespace App\Acl\Infrastructure\Repository;

use App\Acl\Domain\GroupMembership;
use App\Acl\Domain\UserGroup;
use App\Acl\Domain\UserGroupRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineUserGroupRepository implements UserGroupRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function findById(Uuid $id): ?UserGroup
    {
        return $this->em->find(UserGroup::class, $id);
    }

    public function findByName(string $name): ?UserGroup
    {
        return $this->em->getRepository(UserGroup::class)->findOneBy(['name' => $name]);
    }

    public function findAll(): array
    {
        /** @var list<UserGroup> $groups */
        $groups = $this->em->getRepository(UserGroup::class)->findBy([], ['name' => 'ASC']);

        return $groups;
    }

    public function save(UserGroup $group): void
    {
        $this->em->persist($group);
    }

    public function remove(UserGroup $group): void
    {
        // The database removes the group's memberships with it. A copy this request loaded, to
        // answer who holds what, would stay managed and point at a group that is gone, and the
        // next flush (the cache invalidation that follows a delete) would fail on it.
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[GroupMembership::class] ?? [] as $membership) {
            if ($membership instanceof GroupMembership && $membership->group() === $group) {
                $this->em->detach($membership);
            }
        }

        $this->em->remove($group);
    }
}
