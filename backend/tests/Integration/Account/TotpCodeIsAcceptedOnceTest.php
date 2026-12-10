<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\Service\VerifyTwoFactorService;
use App\Account\Application\Totp;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Account\Infrastructure\Repository\DoctrineUserRepository;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecretEncryptor;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP as AuthenticatorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock as FrameworkClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Of any number of requests presenting the same TOTP code, one is accepted (ADR-0049).
 *
 * The sequential case (a code that was accepted is refused the second time) is asserted over
 * HTTP in TwoFactorFlowTest. This is the concurrent one: two requests that both find the step
 * unused must not both move it, and the one that loses must not open a session.
 */
#[CoversClass(VerifyTwoFactorService::class)]
final class TotpCodeIsAcceptedOnceTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $em;
    private Clock $clock;
    private UserRepository $users;
    private VerifyTwoFactorService $verify;
    /** @var non-empty-string */
    private string $secret;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::mockTime();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->users = new DoctrineUserRepository($this->em);
        $this->verify = $container->get(VerifyTwoFactorService::class);
        $secret = $container->get(Totp::class)->generateSecret();
        \assert('' !== $secret);
        $this->secret = $secret;
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    public function testTheStepMovesForwardOnlyAndOncePerStep(): void
    {
        $user = $this->enrolledUser();

        $this->em->wrapInTransaction(function () use ($user): void {
            self::assertTrue($this->users->advanceTotpTimestep($user->id(), 100), 'the first code for a step is fresh');
            self::assertFalse($this->users->advanceTotpTimestep($user->id(), 100), 'the same step a second time is a replay');
            self::assertFalse($this->users->advanceTotpTimestep($user->id(), 99), 'an earlier step is a replay');
            self::assertTrue($this->users->advanceTotpTimestep($user->id(), 101), 'a later step is fresh');
        });
    }

    public function testTwoRequestsWithTheSameCodeOpenOneSession(): void
    {
        $user = $this->enrolledUser();
        $code = AuthenticatorCode::createFromSecret($this->secret, FrameworkClock::get())->now();

        // The other request has accepted this very code, and committed, by the time this one writes.
        $window = RaceWindow::beforeStatement('/^UPDATE "user" SET last_totp_timestep/', function () use ($user): void {
            $this->em->getConnection()->executeStatement(
                'UPDATE "user" SET last_totp_timestep = :step WHERE id = :id',
                ['step' => intdiv(FrameworkClock::get()->now()->getTimestamp(), 30), 'id' => $user->id()->toRfc4122()],
            );
        });

        $refused = false;
        try {
            ($this->verify)($user->id(), $code, '203.0.113.9', 'phpunit');
        } catch (AccountException) {
            $refused = true;
        }

        self::assertTrue($window->fired(), 'The race window never opened: the service never recorded the step.');
        self::assertTrue($refused, 'the loser of the race must be refused');
        self::assertSame(
            0,
            Sql::int($this->em->getConnection(), 'SELECT COUNT(*) FROM refresh_token WHERE user_id = :id', ['id' => $user->id()->toRfc4122()]),
            'the loser of the race opened a session',
        );
    }

    /**
     * The tolerance is one step either side (ADR-0050), and a code inside it is still spent once:
     * what makes a wider window safe is exactly the rule this file is about.
     */
    public function testACodeFromThePreviousStepIsAcceptedOnceAndThenRefused(): void
    {
        $user = $this->enrolledUser();
        $previous = AuthenticatorCode::createFromSecret($this->secret, FrameworkClock::get())
            ->at(max(0, FrameworkClock::get()->now()->getTimestamp() - 30));

        $session = ($this->verify)($user->id(), $previous, '203.0.113.9', 'phpunit');
        self::assertSame($user->id()->toRfc4122(), $session->userId, 'a code from the previous step opens the session');

        $this->em->clear();
        $this->expectException(AccountException::class);
        ($this->verify)($user->id(), $previous, '203.0.113.9', 'phpunit');
    }

    public function testAStepAtOrBeforeTheLastAcceptedOneIsRefusedEvenWhenItIsWithinTolerance(): void
    {
        $user = $this->enrolledUser();
        $now = FrameworkClock::get()->now()->getTimestamp();
        $next = AuthenticatorCode::createFromSecret($this->secret, FrameworkClock::get())->at(max(0, $now + 30));
        $current = AuthenticatorCode::createFromSecret($this->secret, FrameworkClock::get())->at(max(0, $now));

        ($this->verify)($user->id(), $next, '203.0.113.9', 'phpunit');
        $this->em->clear();

        // The next step was accepted, so the current one is behind the recorded step: a code seen
        // a moment ago must not become usable because the window is wider than the step.
        $this->expectException(AccountException::class);
        ($this->verify)($user->id(), $current, '203.0.113.9', 'phpunit');
    }

    private function enrolledUser(): User
    {
        $encryptor = self::getContainer()->get(SecretEncryptor::class);

        $user = new User('totp-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $this->clock->now());
        $user->beginTotpEnrollment($encryptor->encrypt($this->secret));
        $user->confirmTotpEnrollment();
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();

        return $user;
    }
}
