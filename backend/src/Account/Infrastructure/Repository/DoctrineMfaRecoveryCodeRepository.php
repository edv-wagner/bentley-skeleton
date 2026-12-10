<?php

declare(strict_types=1);

namespace App\Account\Infrastructure\Repository;

use App\Account\Domain\MfaRecoveryCode;
use App\Account\Domain\MfaRecoveryCodeRepository;
use App\Account\Domain\RecoveryCodeHashScheme;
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

    public function spend(Uuid $userId, string $keyedHash, string $legacyHash, DateTimeImmutable $now): bool
    {
        $affected = $this->em->createQueryBuilder()
            ->update(MfaRecoveryCode::class, 'c')
            ->set('c.usedAt', ':now')
            ->where('IDENTITY(c.user) = :userId')
            ->andWhere('(c.hashScheme = :keyedScheme AND c.codeHash = :keyedHash) OR (c.hashScheme = :legacyScheme AND c.codeHash = :legacyHash)')
            ->andWhere('c.usedAt IS NULL')
            ->setParameter('now', $now)
            ->setParameter('userId', $userId->toRfc4122())
            ->setParameter('keyedScheme', RecoveryCodeHashScheme::HmacSha256)
            ->setParameter('keyedHash', $keyedHash)
            ->setParameter('legacyScheme', RecoveryCodeHashScheme::Sha256)
            ->setParameter('legacyHash', $legacyHash)
            ->getQuery()
            ->execute();

        return 1 === (int) $affected;
    }
}
