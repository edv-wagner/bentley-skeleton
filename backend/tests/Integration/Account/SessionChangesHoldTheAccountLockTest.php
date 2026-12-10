<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\RecoveryCodeHasher;
use App\Account\Application\Service\RevokeAllSessionsService;
use App\Account\Application\Service\RotateRefreshTokenService;
use App\Account\Application\Service\SignInService;
use App\Account\Application\Service\UseTwoFactorRecoveryService;
use App\Account\Domain\MfaRecoveryCode;
use App\Account\Domain\RecoveryCodeHashScheme;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\TokenHash;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Whatever opens, renews or ends a session does it holding the account row (ADR-0049).
 *
 * The guarantees in the neighbouring tests (one successor per token, no session after a reset,
 * and so on) all come from one fact: these services serialise on the user row, and every one of
 * them takes the same lock. This asserts the fact itself, from a second real connection, at the
 * moment each service writes: a `SELECT ... FOR UPDATE NOWAIT` on the account must be refused.
 *
 * It needs the rows committed, because a lock held by an uncommitted transaction on another
 * connection is invisible to a test that shares one: the class opts out of the per-test rollback
 * and removes what it created.
 */
#[SkipDatabaseRollback]
#[CoversClass(RotateRefreshTokenService::class)]
#[CoversClass(RevokeAllSessionsService::class)]
#[CoversClass(UseTwoFactorRecoveryService::class)]
#[CoversClass(SignInService::class)]
final class SessionChangesHoldTheAccountLockTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private Connection $other;

    /** @var list<string> */
    private array $created = [];

    /** @var bool|null whether a second connection found the account row free at the write */
    private ?bool $rowWasFree = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->rowWasFree = null;
        $this->created = [];

        $this->other = Sql::anotherConnection($this->em->getConnection());
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();

        $connection = $this->em->getConnection();
        foreach ($this->created as $id) {
            // What the services recorded about the accounts, which no foreign key ties to them.
            $connection->executeStatement('DELETE FROM security_event WHERE actor_id = :id OR payload::text LIKE :like', ['id' => $id, 'like' => '%'.$id.'%']);
            $connection->executeStatement('DELETE FROM mfa_recovery_code WHERE user_id = :id', ['id' => $id]);
            $connection->executeStatement('DELETE FROM refresh_token WHERE user_id = :id', ['id' => $id]);
            $connection->executeStatement('DELETE FROM "user" WHERE id = :id', ['id' => $id]);
        }

        $this->other->close();
        parent::tearDown();
    }

    public function testRotationHoldsTheAccountWhenItConsumesTheToken(): void
    {
        ['user' => $user, 'plaintext' => $plaintext] = $this->sessionOf($this->user());
        $this->probeAt('/^UPDATE refresh_token SET used_at/', $user);

        (self::getContainer()->get(RotateRefreshTokenService::class))($plaintext, '', '203.0.113.9', 'phpunit');

        $this->assertHeld();
    }

    public function testRevokingEverySessionHoldsTheAccountWhenItRevokes(): void
    {
        $user = $this->user();
        $this->sessionOf($user);
        $this->probeAt('/^UPDATE refresh_token SET revoked_at/', $user);

        (self::getContainer()->get(RevokeAllSessionsService::class))($user->id());

        $this->assertHeld();
    }

    public function testARecoveryCodeHoldsTheAccountWhenItIsSpent(): void
    {
        $user = $this->user();
        $managed = $this->em->find(User::class, $user->id());
        self::assertInstanceOf(User::class, $managed);
        $this->em->persist(new MfaRecoveryCode(self::getContainer()->get(RecoveryCodeHasher::class)->keyed('4815162342'), $managed, $this->clock->now(), RecoveryCodeHashScheme::HmacSha256));
        $this->em->flush();
        $this->em->clear();
        $this->probeAt('/^UPDATE mfa_recovery_code/', $user);

        (self::getContainer()->get(UseTwoFactorRecoveryService::class))($user->id(), '4815162342', '203.0.113.9', 'phpunit');

        $this->assertHeld();
    }

    public function testSigningInHoldsTheAccountWhenItOpensTheSession(): void
    {
        $user = $this->user();
        $this->probeAt('/^INSERT INTO refresh_token/', $user);

        (self::getContainer()->get(SignInService::class))($user->username(), 'the-password', '203.0.113.9', 'phpunit');

        $this->assertHeld();
    }

    /**
     * @param non-empty-string $writePattern
     */
    private function probeAt(string $writePattern, User $user): void
    {
        RaceWindow::beforeStatement($writePattern, function () use ($user): void {
            try {
                $this->other->executeStatement('SET lock_timeout = 0');
                $this->other->beginTransaction();
                $this->other->fetchOne('SELECT 1 FROM "user" WHERE id = :id FOR UPDATE NOWAIT', ['id' => $user->id()->toRfc4122()]);
                $this->rowWasFree = true;
            } catch (Throwable $e) {
                // 55P03, lock_not_available: the row is held by the service's transaction.
                $this->rowWasFree = $e instanceof LockWaitTimeoutException || str_contains($e->getMessage(), '55P03') ? false : throw $e;
            } finally {
                if ($this->other->isTransactionActive()) {
                    $this->other->rollBack();
                }
            }
        });
    }

    private function assertHeld(): void
    {
        self::assertNotNull($this->rowWasFree, 'The write was never reached, so the row was never probed.');
        self::assertFalse(
            $this->rowWasFree,
            'the service wrote without holding the account row: another request could have taken it and interleaved',
        );
    }

    private function user(): User
    {
        $user = new User('lock-'.bin2hex(random_bytes(5)), 'the-password', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();
        $this->created[] = $user->id()->toRfc4122();

        return $user;
    }

    /**
     * @return array{user: User, plaintext: string}
     */
    private function sessionOf(User $user): array
    {
        $now = $this->clock->now();
        $plaintext = bin2hex(random_bytes(32));
        $this->em->getConnection()->executeStatement(
            'INSERT INTO refresh_token (id, token_hash, family_id, parent_id, expires_at, created_at, user_id, amr)
             VALUES (:id, :hash, :id, NULL, :expires, :now, :user, \'[]\')',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'hash' => TokenHash::of($plaintext)->value,
                'expires' => $now->modify('+30 days')->format('Y-m-d H:i:s'),
                'now' => $now->format('Y-m-d H:i:s'),
                'user' => $user->id()->toRfc4122(),
            ],
        );

        return ['user' => $user, 'plaintext' => $plaintext];
    }
}
