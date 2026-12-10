<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\RecoveryCodeHasher;
use App\Account\Application\Service\UseTwoFactorRecoveryService;
use App\Account\Domain\AccountException;
use App\Account\Domain\MfaRecoveryCode;
use App\Account\Domain\RecoveryCodeHashScheme;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\TokenHash;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A recovery code is single-use, however many requests present it, and it does not survive the
 * factor it was minted for (ADR-0049).
 *
 * The service used to read the code, test `isUsed()` in PHP and write `used_at` afterwards, so
 * two requests that both read it before either wrote both passed the test and each opened a
 * session; and a code deleted by a factor reset in that gap was "burned" by an UPDATE that
 * matched no row and raised nothing, after which the session was opened anyway. Each test holds
 * the rival in the gap with {@see RaceWindow}, just before the service writes `used_at`.
 */
#[CoversClass(UseTwoFactorRecoveryService::class)]
final class RecoveryCodeIsSpentOnceTest extends KernelTestCase
{
    private const string CODE = '4815162342';

    private EntityManagerInterface $em;
    private Clock $clock;
    private UseTwoFactorRecoveryService $useRecoveryCode;
    private RecoveryCodeHasher $hasher;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->useRecoveryCode = $container->get(UseTwoFactorRecoveryService::class);
        $this->hasher = $container->get(RecoveryCodeHasher::class);
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    /**
     * Two requests present the same code. The other one commits its use, and the session it
     * opened, after this one has read the code as unused.
     */
    public function testOneRecoveryCodeOpensOneSession(): void
    {
        $user = $this->userWithRecoveryCode();

        $window = RaceWindow::beforeStatement('/^UPDATE mfa_recovery_code/', function () use ($user): void {
            $this->em->getConnection()->executeStatement(
                'UPDATE mfa_recovery_code SET used_at = :now WHERE user_id = :user AND code_hash = :hash',
                ['now' => $this->now(), 'user' => $user->id()->toRfc4122(), 'hash' => $this->hasher->keyed(self::CODE)],
            );
            $this->commitASession($user);
        });

        $refused = $this->isRefused($user);

        self::assertTrue($window->fired(), 'The race window never opened: the service never wrote the code.');
        // At most the rival's. The rival's rows live on the loser's connection here, so when the
        // loser is refused and its transaction rolls back they go with it: 0 is as right as 1.
        self::assertLessThanOrEqual(1, $this->sessionsOf($user), 'one recovery code opened two sessions');
        self::assertTrue($refused, 'the loser of the race must be refused');
    }

    /**
     * The owner (or an administrator) resets the second factor while a request holding one of
     * its codes is in flight. The reset deletes the codes and ends the sessions; nothing may open
     * a session after it.
     */
    public function testARecoveryCodeInFlightDuringAFactorResetOpensNoSession(): void
    {
        $user = $this->userWithRecoveryCode();

        $window = RaceWindow::beforeStatement('/^UPDATE mfa_recovery_code/', function () use ($user): void {
            $connection = $this->em->getConnection();
            $connection->executeStatement(
                'DELETE FROM mfa_recovery_code WHERE user_id = :user',
                ['user' => $user->id()->toRfc4122()],
            );
            $connection->executeStatement(
                'UPDATE "user" SET totp_secret_encrypted = NULL, mfa_required = false, tokens_valid_after = :after WHERE id = :user',
                ['after' => $this->clock->now()->modify('+1 second')->format('Y-m-d H:i:s'), 'user' => $user->id()->toRfc4122()],
            );
        });

        $refused = $this->isRefused($user);

        self::assertTrue($window->fired(), 'The race window never opened: the service never wrote the code.');
        self::assertSame(0, $this->sessionsOf($user), 'a session was opened after the second factor was reset');
        self::assertTrue($refused, 'a code the reset deleted must be refused');
    }

    public function testAnUncontestedRecoveryCodeOpensASessionOnceAndThenIsRefused(): void
    {
        $user = $this->userWithRecoveryCode();

        $session = ($this->useRecoveryCode)($user->id(), '4815-162-342', '203.0.113.9', 'phpunit');

        self::assertNotSame('', $session->refreshToken);
        self::assertSame(1, $this->sessionsOf($user));
        self::assertTrue($this->isRefused($user), 'a spent code is refused');
        self::assertSame(1, $this->sessionsOf($user));
    }

    // ------------------------------------------------------------------ the competing request

    private function commitASession(User $user): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO refresh_token (id, token_hash, family_id, parent_id, expires_at, created_at, user_id, amr)
             VALUES (:id, :hash, :id, NULL, :expires, :now, :user, \'["totp"]\')',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'hash' => TokenHash::of(bin2hex(random_bytes(16)))->value,
                'expires' => $this->clock->now()->modify('+30 days')->format('Y-m-d H:i:s'),
                'now' => $this->now(),
                'user' => $user->id()->toRfc4122(),
            ],
        );
    }

    // ------------------------------------------------------------------ helpers

    private function isRefused(User $user): bool
    {
        try {
            ($this->useRecoveryCode)($user->id(), self::CODE, '203.0.113.9', 'phpunit');
        } catch (AccountException) {
            return true;
        }

        return false;
    }

    private function userWithRecoveryCode(): User
    {
        $user = new User('recovery-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $this->clock->now());
        $user->beginTotpEnrollment('ciphertext-not-read-by-this-path');
        $user->confirmTotpEnrollment();

        $this->em->persist($user);
        $this->em->persist(new MfaRecoveryCode($this->hasher->keyed(self::CODE), $user, $this->clock->now(), RecoveryCodeHashScheme::HmacSha256));
        $this->em->flush();
        // A request starts with an empty identity map: the service reads the code itself.
        $this->em->clear();

        return $user;
    }

    private function sessionsOf(User $user): int
    {
        return Sql::int(
            $this->em->getConnection(),
            'SELECT COUNT(*) FROM refresh_token WHERE user_id = :user AND parent_id IS NULL',
            ['user' => $user->id()->toRfc4122()],
        );
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
