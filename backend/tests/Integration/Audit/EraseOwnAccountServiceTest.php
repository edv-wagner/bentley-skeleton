<?php

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Account\Application\PasswordHasher;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserStatus;
use App\Audit\Application\Service\EraseOwnAccountService;
use App\Shared\Domain\Clock;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Re-confirming the credentials is part of the erasure, not a step before it: a refusal leaves no
 * trace of an erasure having been asked for, and the account exactly as it was.
 */
#[CoversClass(EraseOwnAccountService::class)]
final class EraseOwnAccountServiceTest extends KernelTestCase
{
    private const string PASSWORD = 'the-current-password-4x';

    private EntityManagerInterface $em;
    private EraseOwnAccountService $erase;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->erase = $container->get(EraseOwnAccountService::class);

        $this->user = new User(
            'erase-own-'.bin2hex(random_bytes(5)),
            $container->get(PasswordHasher::class)->hash(self::PASSWORD),
            $container->get(Clock::class)->now(),
        );
        $this->em->persist($this->user);
        $this->em->flush();
    }

    public function testAWrongPasswordErasesNothingAndRecordsNoErasure(): void
    {
        try {
            ($this->erase)($this->user->id(), 'not-the-password', null);
            self::fail('A wrong password must refuse the erasure.');
        } catch (AccountException) {
            // expected
        }

        $this->em->refresh($this->user);
        self::assertSame(UserStatus::Active, $this->user->status());
        self::assertSame(0, $this->erasureEvents());
    }

    public function testTheRightPasswordErasesAndRecordsTheOwnerAsActorAndSubject(): void
    {
        $result = ($this->erase)($this->user->id(), self::PASSWORD, null);

        self::assertTrue($result['erased']);
        $this->em->refresh($this->user);
        self::assertSame(UserStatus::Anonymised, $this->user->status());
        self::assertSame(1, $this->erasureEvents());
    }

    private function erasureEvents(): int
    {
        $count = $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM security_event WHERE type = 'gdpr_erasure_requested' AND actor_id = :id AND payload->>'subjectId' = :id",
            ['id' => $this->user->id()->toRfc4122()],
        );

        return \is_int($count) || \is_string($count) ? (int) $count : -1;
    }
}
