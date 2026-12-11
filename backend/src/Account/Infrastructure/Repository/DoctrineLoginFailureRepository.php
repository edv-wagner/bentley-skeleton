<?php

declare(strict_types=1);

namespace App\Account\Infrastructure\Repository;

use App\Account\Domain\LoginFailureRepository;
use App\Account\Domain\SignInSource;
use App\Account\Domain\SourceLock;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineLoginFailureRepository implements LoginFailureRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function lockedUntil(Uuid $userId, SignInSource $source, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT locked_until FROM login_failure WHERE user_id = :user AND source = :source AND locked_until > :now',
            ['user' => $userId->toRfc4122(), 'source' => $source->key(), 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        // No row, or a row that is not locked at `$now`, is `false`.
        if (!\is_string($value)) {
            return null;
        }

        $until = $this->em->getConnection()->convertToPHPValue($value, Types::DATETIME_IMMUTABLE);

        return $until instanceof DateTimeImmutable ? $until : null;
    }

    public function recordFailure(Uuid $userId, SignInSource $source, DateTimeImmutable $now): int
    {
        // One statement: the row is created by the first failure and counted by every later one,
        // and two failures that arrive together are both counted whichever creates the row.
        $count = $this->em->getConnection()->fetchOne(
            'INSERT INTO login_failure (id, user_id, source, failed_count, updated_at)'
            .' VALUES (:id, :user, :source, 1, :now)'
            .' ON CONFLICT (user_id, source) DO UPDATE SET failed_count = login_failure.failed_count + 1, updated_at = :now'
            .' RETURNING failed_count',
            ['id' => Uuid::v7()->toRfc4122(), 'user' => $userId->toRfc4122(), 'source' => $source->key(), 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return \is_int($count) ? $count : 0;
    }

    public function lockUntil(Uuid $userId, SignInSource $source, DateTimeImmutable $until): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE login_failure SET locked_until = GREATEST(COALESCE(locked_until, :until), :until)'
            .' WHERE user_id = :user AND source = :source',
            ['until' => $until, 'user' => $userId->toRfc4122(), 'source' => $source->key()],
            ['until' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function clear(Uuid $userId, SignInSource $source): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM login_failure WHERE user_id = :user AND source = :source',
            ['user' => $userId->toRfc4122(), 'source' => $source->key()],
        );
    }

    public function activeLocksOf(Uuid $userId, DateTimeImmutable $now, int $limit): array
    {
        $connection = $this->em->getConnection();
        $rows = $connection->fetchAllAssociative(
            'SELECT source, failed_count, locked_until FROM login_failure'
            .' WHERE user_id = :user AND locked_until > :now ORDER BY locked_until DESC, source LIMIT '.max(1, $limit),
            ['user' => $userId->toRfc4122(), 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        $locks = [];
        foreach ($rows as $row) {
            $until = $connection->convertToPHPValue($row['locked_until'], Types::DATETIME_IMMUTABLE);
            \assert(\is_string($row['source']) && \is_int($row['failed_count']) && $until instanceof DateTimeImmutable);
            $locks[] = SourceLock::of($row['source'], $row['failed_count'], $until);
        }

        return $locks;
    }

    public function clearAllOf(Uuid $userId): int
    {
        return (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM login_failure WHERE user_id = :user',
            ['user' => $userId->toRfc4122()],
        );
    }

    public function deleteQuietSince(DateTimeImmutable $cutoff, DateTimeImmutable $now): int
    {
        return (int) $this->em->getConnection()->executeStatement(
            'DELETE FROM login_failure WHERE updated_at < :cutoff AND (locked_until IS NULL OR locked_until <= :now)',
            ['cutoff' => $cutoff, 'now' => $now],
            ['cutoff' => Types::DATETIME_IMMUTABLE, 'now' => Types::DATETIME_IMMUTABLE],
        );
    }
}
