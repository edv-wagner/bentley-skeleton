<?php

declare(strict_types=1);

namespace App\Account\Infrastructure\Repository;

use App\Account\Domain\AccountFailures;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineUserRepository implements UserRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function findById(Uuid $id): ?User
    {
        return $this->em->find(User::class, $id);
    }

    public function lockById(Uuid $id): ?User
    {
        $user = $this->em->find(User::class, $id);

        if (!$user instanceof User) {
            return null;
        }

        // `find` returns the copy this request already holds, which may predate whatever another
        // transaction committed since. The refresh both locks the row and replaces that copy.
        $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);

        return $user;
    }

    public function findByUsername(string $username): ?User
    {
        // No strtolower() here on purpose: the column is citext, so the database compares
        // case-insensitively. Normalising in PHP as well would hide that, and the next query
        // written without it would behave differently for no visible reason.
        return $this->em->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    public function recordFailedLogin(Uuid $id, DateTimeImmutable $now, int $windowSeconds): AccountFailures
    {
        $connection = $this->em->getConnection();

        $row = $connection->fetchAssociative(
            'UPDATE "user" SET'
            .' failed_login_count = failed_login_count + 1,'
            .' failure_window_count = CASE WHEN failure_window_started_at IS NULL OR failure_window_started_at <= :edge THEN 1 ELSE failure_window_count + 1 END,'
            .' failure_window_started_at = CASE WHEN failure_window_started_at IS NULL OR failure_window_started_at <= :edge THEN :now ELSE failure_window_started_at END'
            .' WHERE id = :id RETURNING failed_login_count, failure_window_count, failure_window_started_at',
            [
                'edge' => $now->modify(\sprintf('-%d seconds', $windowSeconds)),
                'now' => $now,
                'id' => $id->toRfc4122(),
            ],
            ['edge' => Types::DATETIME_IMMUTABLE, 'now' => Types::DATETIME_IMMUTABLE],
        );

        // A missing row returns nothing. The caller has just loaded this account, so that is an
        // account erased in the meantime, which has no count to speak of.
        if (false === $row) {
            return new AccountFailures(0, 0, $now);
        }

        $startedAt = $connection->convertToPHPValue($row['failure_window_started_at'], Types::DATETIME_IMMUTABLE);
        \assert(\is_int($row['failed_login_count']) && \is_int($row['failure_window_count']));

        return new AccountFailures(
            $row['failed_login_count'],
            $row['failure_window_count'],
            $startedAt instanceof DateTimeImmutable ? $startedAt : $now,
        );
    }

    public function lockUntil(Uuid $id, DateTimeImmutable $until): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET locked_until = GREATEST(COALESCE(locked_until, :until), :until) WHERE id = :id',
            ['until' => $until, 'id' => $id->toRfc4122()],
            ['until' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function clearLock(Uuid $id): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET locked_until = NULL, failed_login_count = 0, failure_window_count = 0, failure_window_started_at = NULL WHERE id = :id',
            ['id' => $id->toRfc4122()],
        );
    }

    public function advanceTotpTimestep(Uuid $id, int $step): bool
    {
        $affected = $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET last_totp_timestep = :step WHERE id = :id AND (last_totp_timestep IS NULL OR last_totp_timestep < :step)',
            ['step' => $step, 'id' => $id->toRfc4122()],
        );

        return 1 === $affected;
    }

    public function existsByUsername(string $username): bool
    {
        $count = $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->where('u.username = :username')
            ->setParameter('username', $username)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    public function save(User $user): void
    {
        $this->em->persist($user);
    }

    public function findAllPaginated(int $offset, int $limit): array
    {
        /** @var list<User> $users */
        $users = $this->em->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->orderBy('u.createdAt', 'DESC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $users;
    }

    public function countAll(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
