<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\Service\AuthenticateUserService;
use App\Account\Domain\AccountException;
use App\Account\Domain\SignInSource;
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
use Symfony\Component\Uid\Uuid;

/**
 * The failed-login counter counts every failure, however many requests fail at once (ADR-0049).
 *
 * The counter used to be read into the entity, incremented in PHP and written back as an absolute
 * value, so requests that failed at the same time each wrote "the value I read, plus one" and
 * all but one of their failures were lost: parallel guesses came out with a short back-off and,
 * if enough overlapped, never reached the threshold at all.
 *
 * Two counts are kept since ADR-0050: the failures of the account (informational, and the base of
 * its hourly ceiling) and the failures of one source address against it (which is what locks).
 * Both are held to the same rule.
 */
#[CoversClass(AuthenticateUserService::class)]
final class FailedLoginCountIsAtomicTest extends KernelTestCase
{
    private const string PASSWORD = 'the-right-password';
    private const string ADDRESS = '203.0.113.9';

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

    /** The same race on the count of the source, which is the one that locks. */
    public function testTwoConcurrentFailuresFromOneSourceAreBothCounted(): void
    {
        $user = $this->user();
        $source = SignInSource::fromAddress(self::ADDRESS);
        $this->failToSignIn($user);
        self::assertSame(1, $this->failedFromSource($user), 'the first failure creates the count of the source');

        $window = RaceWindow::beforeStatement('/^INSERT INTO login_failure/', function () use ($user, $source): void {
            $this->em->getConnection()->executeStatement(
                'UPDATE login_failure SET failed_count = failed_count + 1 WHERE user_id = :id AND source = :source',
                ['id' => $user->id()->toRfc4122(), 'source' => $source->key()],
            );
        });

        $this->failToSignIn($user);

        self::assertTrue($window->fired(), 'The race window never opened: the service never counted the source.');
        self::assertSame(3, $this->failedFromSource($user), 'a failure from the source was lost');
    }

    /** Two requests that each see no row for the source, and both create it. */
    public function testTwoFirstFailuresFromANewSourceAreBothCounted(): void
    {
        $user = $this->user();
        $source = SignInSource::fromAddress(self::ADDRESS);

        $window = RaceWindow::beforeStatement('/^INSERT INTO login_failure/', function () use ($user, $source): void {
            $this->em->getConnection()->executeStatement(
                'INSERT INTO login_failure (id, user_id, source, failed_count, updated_at) VALUES (:id, :user, :source, 1, NOW())',
                ['id' => Uuid::v7()->toRfc4122(), 'user' => $user->id()->toRfc4122(), 'source' => $source->key()],
            );
        });

        $this->failToSignIn($user);

        self::assertTrue($window->fired());
        self::assertSame(2, $this->failedFromSource($user), 'the request that lost the race to create the row was not counted');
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
            ($this->authenticate)($user->username(), self::PASSWORD, $this->source());
            self::fail('A locked account signed in with the correct password.');
        } catch (AccountException $locked) {
            self::assertStringContainsString('Too many failed attempts', $locked->getMessage());
        }

        self::assertSame(5, $this->failedLogins($user), 'a refused attempt on a locked account is not another failure');
    }

    public function testEachFailureBeyondTheThresholdDoublesTheLock(): void
    {
        $user = $this->user();
        $this->seedSourceFailures($user, 5, $this->clock->now()->modify('-1 minute'));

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

        ($this->authenticate)($user->username(), self::PASSWORD, $this->source());

        self::assertSame(0, $this->failedLogins($user));
        self::assertSame(0, $this->failedFromSource($user), 'the count of the source goes with the success');
        self::assertNull($this->lockedUntil($user));
    }

    public function testALockThatHasExpiredNoLongerRefusesTheCorrectPassword(): void
    {
        $user = $this->user();
        $this->seedSourceFailures($user, 5, $this->clock->now()->modify('-1 second'));

        $signedIn = ($this->authenticate)($user->username(), self::PASSWORD, $this->source());

        self::assertTrue($signedIn->id()->equals($user->id()));
    }

    // ------------------------------------------------------------------ helpers

    private function failToSignIn(User $user): void
    {
        // Each attempt is its own request: it starts from what the database says, not from the
        // copy the previous one left in the identity map.
        $this->em->clear();

        try {
            ($this->authenticate)($user->username(), 'a-wrong-password', $this->source());
            self::fail('A wrong password signed in.');
        } catch (AccountException $failure) {
            self::assertSame(ProblemKind::Unauthenticated, $failure->kind());
        }
    }

    private function source(): SignInSource
    {
        return SignInSource::fromAddress(self::ADDRESS);
    }

    private function seedSourceFailures(User $user, int $count, DateTimeImmutable $lockedUntil): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO login_failure (id, user_id, source, failed_count, locked_until, updated_at) VALUES (:id, :user, :source, :count, :until, NOW())',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'user' => $user->id()->toRfc4122(),
                'source' => $this->source()->key(),
                'count' => $count,
                'until' => $lockedUntil->format('Y-m-d H:i:s'),
            ],
        );
    }

    private function failedFromSource(User $user): int
    {
        return Sql::int(
            $this->em->getConnection(),
            'SELECT COALESCE(SUM(failed_count), 0) FROM login_failure WHERE user_id = :id AND source = :source',
            ['id' => $user->id()->toRfc4122(), 'source' => $this->source()->key()],
        );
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

    /** The lock of the source: what a run of failures from one address earns. */
    private function lockedUntil(User $user): ?DateTimeImmutable
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT locked_until FROM login_failure WHERE user_id = :id AND source = :source',
            ['id' => $user->id()->toRfc4122(), 'source' => $this->source()->key()],
        );

        if (!\is_string($value)) {
            return null;
        }

        $until = new DateTimeImmutable($value, new DateTimeZone('UTC'));

        // A lock that has run out reads as no lock.
        return $until > $this->clock->now() ? $until : null;
    }
}
