<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\IssuedSession;
use App\Account\Application\Service\SignInService;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A sign-in that verified the old password cannot finish after the password was reset (ADR-0049).
 *
 * Revocation by timestamp (ADR-0048) only reaches sessions that started before the reset. A
 * sign-in that had already verified the old password, and was still working when the reset
 * committed, opened its session afterwards, with a refresh token the reset never saw: it holds
 * for the life of the refresh family, which is what the reset exists to end. The sign-in now takes
 * the account row's lock and re-checks the credential it verified before it opens anything.
 *
 * The competitor commits the reset at the first of two points: just before the sign-in locks the
 * row (the fixed code) or just before it inserts its session (the code without the lock). Which
 * one is reached is the only thing the fix changes; both leave the rival in the same gap.
 */
#[CoversClass(SignInService::class)]
final class SignInDoesNotOutliveAPasswordResetTest extends KernelTestCase
{
    private const string OLD = 'the-old-password';
    private const string NEW = 'the-temporary-one';

    private EntityManagerInterface $em;
    private Clock $clock;
    private SignInService $signIn;
    private bool $reset = false;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->signIn = $container->get(SignInService::class);
        $this->reset = false;
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    public function testASignInThatVerifiedTheOldPasswordOpensNoSessionAfterTheReset(): void
    {
        $user = $this->user();

        $resetOnce = fn () => $this->resetPassword($user);
        RaceWindow::beforeStatement('/FOR UPDATE/', $resetOnce);
        RaceWindow::beforeStatement('/^INSERT INTO refresh_token/', $resetOnce);

        $this->assertNoSessionAfterReset($user);
    }

    /**
     * The same, but the reset lands after the credential check has finished and before the
     * sign-in completes: the first lock (the check's own) is let through, the second is not.
     */
    public function testAResetBetweenTheCheckAndTheCompletionIsRefused(): void
    {
        $user = $this->user();

        RaceWindow::beforeStatement('/FOR UPDATE/', function () use ($user): void {
            RaceWindow::beforeStatement('/FOR UPDATE/', fn () => $this->resetPassword($user));
            RaceWindow::beforeStatement('/^INSERT INTO refresh_token/', fn () => $this->resetPassword($user));
        });

        $this->assertNoSessionAfterReset($user);
    }

    public function testAnUncontestedSignInStillOpensASession(): void
    {
        $user = $this->user();

        $session = ($this->signIn)($user->username(), self::OLD, '203.0.113.9', 'phpunit');

        self::assertInstanceOf(IssuedSession::class, $session);
        self::assertSame(
            1,
            Sql::int(
                $this->em->getConnection(),
                'SELECT COUNT(*) FROM refresh_token WHERE user_id = :id',
                ['id' => $user->id()->toRfc4122()],
            ),
        );
    }

    private function resetPassword(User $user): void
    {
        if ($this->reset) {
            return;
        }
        $this->reset = true;

        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET password_hash = :hash, tokens_valid_after = :after WHERE id = :id',
            [
                'hash' => self::NEW,
                'after' => $this->clock->now()->modify('+1 second')->format('Y-m-d H:i:s'),
                'id' => $user->id()->toRfc4122(),
            ],
        );
    }

    private function assertNoSessionAfterReset(User $user): void
    {
        $refused = false;
        try {
            ($this->signIn)($user->username(), self::OLD, '203.0.113.9', 'phpunit');
        } catch (AccountException) {
            $refused = true;
        }

        self::assertTrue($this->reset, 'The race window never opened.');
        self::assertSame(
            0,
            Sql::int(
                $this->em->getConnection(),
                'SELECT COUNT(*) FROM refresh_token WHERE user_id = :id AND revoked_at IS NULL',
                ['id' => $user->id()->toRfc4122()],
            ),
            'a sign-in that verified the old password opened a session after the password was reset',
        );
        self::assertTrue($refused, 'the sign-in must be refused, not succeed without a session');
    }

    private function user(): User
    {
        $user = new User('signin-'.bin2hex(random_bytes(5)), self::OLD, $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();

        return $user;
    }
}
