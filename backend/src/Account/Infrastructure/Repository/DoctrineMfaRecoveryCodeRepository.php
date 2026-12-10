<?php

declare(strict_types=1);

namespace App\Account\Infrastructure\Repository;

use App\Account\Domain\MfaRecoveryCode;
use App\Account\Domain\MfaRecoveryCodeRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineMfaRecoveryCodeRepository implements MfaRecoveryCodeRepository
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function save(MfaRecoveryCode $code): void
    {
        $this->em->persist($code);
    }

    public function deleteAllForUser(Uuid $userId): void
    {
        $this->em->createQueryBuilder()
            ->delete(MfaRecoveryCode::class, 'c')
            ->where('IDENTITY(c.user) = :userId')
            ->setParameter('userId', $userId->toRfc4122())
            ->getQuery()
            ->execute();
    }

    public function spend(Uuid $userId, string $codeHash, DateTimeImmutable $now): bool
    {
        $affected = $this->em->createQueryBuilder()
            ->update(MfaRecoveryCode::class, 'c')
            ->set('c.usedAt', ':now')
            ->where('IDENTITY(c.user) = :userId')
            ->andWhere('c.codeHash = :codeHash')
            ->andWhere('c.usedAt IS NULL')
            ->setParameter('now', $now)
            ->setParameter('userId', $userId->toRfc4122())
            ->setParameter('codeHash', $codeHash)
            ->getQuery()
            ->execute();

        return 1 === (int) $affected;
    }
}
