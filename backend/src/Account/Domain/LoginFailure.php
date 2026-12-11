<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * The failed sign-ins of one account from one source, and the lock they earned (ADR-0050).
 *
 * The table exists so that the lockout can be per account AND source: a row per pair, created by
 * the first failure and removed by the first success. Rows are written only by the repository's
 * conditional statements (`DoctrineLoginFailureRepository`), never through the unit of work, so
 * that failures that arrive together are all counted (ADR-0049). The class is the mapping the
 * schema is derived from, and is not instantiated by the application.
 */
#[ORM\Entity]
#[ORM\Table(name: 'login_failure')]
#[ORM\UniqueConstraint(name: 'uniq_login_failure_user_source', columns: ['user_id', 'source'])]
class LoginFailure
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(type: 'integer')]
    private int $failedCount = 0;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $lockedUntil = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(type: 'string', length: 64)]
        private string $source,
        #[ORM\Column(type: 'datetime_immutable')]
        private DateTimeImmutable $updatedAt,
    ) {
        $this->id = Uuid::v7();
    }

    public function user(): User
    {
        return $this->user;
    }

    public function source(): string
    {
        return $this->source;
    }

    public function failedCount(): int
    {
        return $this->failedCount;
    }

    public function lockedUntil(): ?DateTimeImmutable
    {
        return $this->lockedUntil;
    }
}
