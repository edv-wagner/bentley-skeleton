<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\Service\AuthenticateUserService;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\ProblemKind;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The failed-login counter counts every failure, however many requests fail at once (ADR-0049).
 *
 * The counter used to be read into the entity, incremented in PHP and written back as an absolute
 * value, so requests that failed at the same time each wrote "the value I read, plus one" and
 * all but one of their failures were lost: parallel guesses came out with a short back-off and,
 * if enough overlapped, never reached the threshold at all.
 */
#[CoversClass(AuthenticateUserService::class)]
final class FailedLoginCountIsAtomicTest extends KernelTestCase
{
    private const string PASSWORD = 'the-right-password';

    private EntityManagerInterface $em;
    private Clock $clock;
    private AuthenticateUserService $authenticate;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->authenticate = $container->get(AuthenticateUserService::class);
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    /**
     * Another guess fails and commits its failure after this one has read the account (count 0)
     * and before this one writes its own.
     */
    public function testTwoConcurrentFailuresAreBothCounted(): void
    {
        $user = $this->user();

        $window = RaceWindow::beforeStatement('/^UPDATE "user" SET failed_login_count/', function () use ($user): void {
            $this->em->getConnection()->executeStatement(
                'UPDATE "user" SET failed_login_count = failed_login_count + 1 WHERE id = :id',
                ['id' => $user->id()->toRfc4122()],
            );
        });

        $this->failToSignIn($user);

        self::assertTrue($window->fired(), 'The race window never opened: the service never wrote the counter.');
        self::assertSame(
            2,
            $this->failedLogins($user),
            'failed_login_count is lower than the number of failures: a concurrent failure was lost',
        );
    }

    public function testTheFifthFailureLocksTheAccountAndTheCorrectPasswordIsThenRefused(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $this->failToSignIn($user);
        }

        self::assertNull($this->lockedUntil($user), 'four failures are below the threshold');

        $this->failToSignIn($user);

        $lockedUntil = $this->lockedUntil($user);
        self::assertNotNull($lockedUntil, 'the fifth failure must lock the account');
        self::assertEqualsWithDelta(60, $lockedUntil->getTimestamp() - $this->clock->now()->getTimestamp(), 3, 'the first lock lasts a minute');

        try {
            ($this->authenticate)($user->username(), self::PASSWORD);
            self::fail('A locked account signed in with the correct password.');
        } catch (AccountException $locked) {
            self::assertStringContainsString('Too many failed attempts', $locked->getMessage());
        }

        self::assertSame(5, $this->failedLogins($user), 'a refused attempt on a locked account is not another failure');
    }

    public function testEachFailureBeyondTheThresholdDoublesTheLock(): void
    {
        $user = $this->user();
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET failed_login_count = 5, locked_until = :past WHERE id = :id',
            ['past' => $this->clock->now()->modify('-1 minute')->format('Y-m-d H:i:s'), 'id' => $user->id()->toRfc4122()],
        );

        $this->failToSignIn($user);

        $lockedUntil = $this->lockedUntil($user);
        self::assertNotNull($lockedUntil);
        self::assertEqualsWithDelta(120, $lockedUntil->getTimestamp() - $this->clock->now()->getTimestamp(), 3, 'the sixth failure doubles the lock');
    }

    public function testASuccessfulSignInClearsTheCounterAndTheLock(): void
    {
        $user = $this->user();
        $this->failToSignIn($user);
        $this->failToSignIn($user);
        self::assertSame(2, $this->failedLogins($user));

        ($this->authenticate)($user->username(), self::PASSWORD);

        self::assertSame(0, $this->failedLogins($user));
        self::assertNull($this->lockedUntil($user));
    }

    public function testALockThatHasExpiredNoLongerRefusesTheCorrectPassword(): void
    {
        $user = $this->user();
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET failed_login_count = 5, locked_until = :past WHERE id = :id',
            ['past' => $this->clock->now()->modify('-1 second')->format('Y-m-d H:i:s'), 'id' => $user->id()->toRfc4122()],
        );

        $signedIn = ($this->authenticate)($user->username(), self::PASSWORD);

        self::assertTrue($signedIn->id()->equals($user->id()));
    }

    // ------------------------------------------------------------------ helpers

    private function failToSignIn(User $user): void
    {
        // Each attempt is its own request: it starts from what the database says, not from the
        // copy the previous one left in the identity map.
        $this->em->clear();

        try {
            ($this->authenticate)($user->username(), 'a-wrong-password');
            self::fail('A wrong password signed in.');
        } catch (AccountException $failure) {
            self::assertSame(ProblemKind::Unauthenticated, $failure->kind());
        }
    }

    private function user(): User
    {
        // The test environment hashes with the plaintext algorithm, so the stored value is the password.
        $user = new User('guess-'.bin2hex(random_bytes(5)), self::PASSWORD, $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();

        return $user;
    }

    private function failedLogins(User $user): int
    {
        return Sql::int(
            $this->em->getConnection(),
            'SELECT failed_login_count FROM "user" WHERE id = :id',
            ['id' => $user->id()->toRfc4122()],
        );
    }

    private function lockedUntil(User $user): ?DateTimeImmutable
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT locked_until FROM "user" WHERE id = :id',
            ['id' => $user->id()->toRfc4122()],
        );

        if (!\is_string($value)) {
            return null;
        }

        $until = new DateTimeImmutable($value, new DateTimeZone('UTC'));

        // The current code stores "a second ago" below the threshold, meaning "not locked".
        return $until > $this->clock->now() ? $until : null;
    }
}
