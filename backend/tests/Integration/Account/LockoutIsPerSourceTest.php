<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\IssuedSession;
use App\Account\Application\Service\SignInService;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\ProblemKind;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A lockout counts failures per account AND source address, so whoever guesses an account's
 * password locks only themselves out (F-06200b0c46, ADR-0050).
 *
 * The lock used to be per account. Anyone who knew a username could fail five logins and keep the
 * owner out, from anywhere, for as long as they cared to repeat it: the lock grew to an hour with
 * each failure and "one more wrong guess" renewed it. Distributed guessing is bounded by a second,
 * looser ceiling per account (50 failures an hour), which a single source cannot reach.
 *
 * The tests go through {@see SignInService}, the way a request does, and name the source by its
 * address.
 */
#[CoversNothing]
final class LockoutIsPerSourceTest extends KernelTestCase
{
    private const string PASSWORD = 'the-right-password';
    private const string ATTACKER = '198.51.100.7';
    private const string OWNER = '203.0.113.20';

    private EntityManagerInterface $em;
    private Clock $clock;
    private SignInService $signIn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->signIn = $container->get(SignInService::class);
    }

    public function testAnAttackerWhoLocksTheirOwnAddressDoesNotLockTheOwnerOut(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failFrom($user, self::ATTACKER);
        }

        try {
            $session = $this->signInFrom($user, self::OWNER);
        } catch (AccountException $refused) {
            self::fail('The owner, with the right password from an address that never failed, was refused because another address failed: "'.$refused->getMessage().'"');
        }

        self::assertSame($user->id()->toRfc4122(), $session->userId, 'the owner, from another address, signs in with the right password');
    }

    public function testTheAddressThatFailedFiveTimesIsRefusedEvenWithTheRightPassword(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failFrom($user, self::ATTACKER);
        }

        try {
            $this->signInFrom($user, self::ATTACKER);
            self::fail('A locked source signed in with the right password.');
        } catch (AccountException $locked) {
            self::assertStringContainsString('Too many failed attempts', $locked->getMessage());
        }

        self::assertSame(5, $this->failedLoginsIn($user), 'a refused attempt on a locked source is not another failure');
    }

    public function testFourFailuresFromOneAddressDoNotLockIt(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $this->failFrom($user, self::ATTACKER);
        }

        $this->assertSignsIn($user, self::ATTACKER);
    }

    public function testASuccessfulSignInClearsTheCountOfThatAddress(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $this->failFrom($user, self::OWNER);
        }

        $this->signInFrom($user, self::OWNER);

        // Four more would be eight in a row had the count survived the success.
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $this->failFrom($user, self::OWNER);
        }

        $this->assertSignsIn($user, self::OWNER, 'the count started again after the successful sign-in');
    }

    public function testAddressesInOneIpv6SubnetShareACount(): void
    {
        $user = $this->user();

        // Five different addresses of one /64: whoever holds a subnet holds 2^64 addresses.
        foreach (['1', '2', '3', '4', '5'] as $host) {
            $this->failFrom($user, '2001:db8:aaaa:bbbb::'.$host);
        }

        try {
            $this->signInFrom($user, '2001:db8:aaaa:bbbb:ffff::9');
            self::fail('A sixth address of the same /64 was not held to the lock of the first five.');
        } catch (AccountException $locked) {
            self::assertStringContainsString('Too many failed attempts', $locked->getMessage());
        }

        $this->assertSignsIn($user, '2001:db8:aaaa:cccc::1', 'another subnet is another source');
    }

    public function testFailuresSpreadOverManyAddressesStayUnderTheCeilingUntilTheFiftieth(): void
    {
        $user = $this->user();

        $this->failManyFromDistinctAddresses($user, 49);

        $this->assertSignsIn($user, self::OWNER, 'forty-nine failures in the hour are below the per-account ceiling: the owner is not locked out');
    }

    public function testTheFiftiethFailureInTheHourLocksTheAccountForEveryAddress(): void
    {
        $user = $this->user();

        $this->failManyFromDistinctAddresses($user, 50);

        try {
            $this->signInFrom($user, self::OWNER);
            self::fail('The account kept accepting guesses after fifty failures in the hour.');
        } catch (AccountException $locked) {
            self::assertStringContainsString('Too many failed attempts', $locked->getMessage());
        }
    }

    public function testTheCeilingStartsOverWhenItsHourHasPassed(): void
    {
        $user = $this->user();
        $this->failManyFromDistinctAddresses($user, 50);
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET failure_window_started_at = :past, locked_until = :past WHERE id = :id',
            ['past' => $this->clock->now()->modify('-1 second')->modify('-1 hour')->format('Y-m-d H:i:s'), 'id' => $user->id()->toRfc4122()],
        );

        $this->assertSignsIn($user, self::OWNER, 'an hour later the account accepts sign-ins again');
    }

    public function testTheLockExpiresAndTheAddressMayTryAgain(): void
    {
        $user = $this->user();

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->failFrom($user, self::ATTACKER);
        }

        $this->em->getConnection()->executeStatement(
            'UPDATE login_failure SET locked_until = :past WHERE user_id = :id',
            ['past' => $this->clock->now()->modify('-1 second')->format('Y-m-d H:i:s'), 'id' => $user->id()->toRfc4122()],
        );

        $this->assertSignsIn($user, self::ATTACKER);
    }

    // ------------------------------------------------------------------ helpers

    private function assertSignsIn(User $user, string $address, string $message = 'the right password from this address signs in'): void
    {
        try {
            $session = $this->signInFrom($user, $address);
        } catch (AccountException $refused) {
            self::fail($message.', but it was refused: "'.$refused->getMessage().'"');
        }

        self::assertSame($user->id()->toRfc4122(), $session->userId, $message);
    }

    private function failManyFromDistinctAddresses(User $user, int $failures): void
    {
        // Four failures from each address, so that no single source reaches its own limit of five
        // and the account ceiling is the only thing that can lock.
        for ($failure = 0; $failure < $failures; ++$failure) {
            $this->failFrom($user, \sprintf('192.0.2.%d', intdiv($failure, 4) + 1));
        }
    }

    private function failFrom(User $user, string $address): void
    {
        $this->em->clear();

        try {
            ($this->signIn)($user->username(), 'a-wrong-password', $address, 'phpunit');
            self::fail('A wrong password signed in.');
        } catch (AccountException $failure) {
            self::assertSame(
                ProblemKind::Unauthenticated,
                $failure->kind(),
                \sprintf('A wrong password from %s was refused for another reason than the password: "%s"', $address, $failure->getMessage()),
            );
        }
    }

    private function signInFrom(User $user, string $address): IssuedSession
    {
        $this->em->clear();

        $session = ($this->signIn)($user->username(), self::PASSWORD, $address, 'phpunit');
        \assert($session instanceof IssuedSession);

        return $session;
    }

    private function user(): User
    {
        // The test environment hashes with the plaintext algorithm, so the stored value is the password.
        $user = new User('lockout-'.bin2hex(random_bytes(5)), self::PASSWORD, $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();

        return $user;
    }

    private function failedLoginsIn(User $user): int
    {
        return Sql::int($this->em->getConnection(), 'SELECT failed_login_count FROM "user" WHERE id = :id', ['id' => $user->id()->toRfc4122()]);
    }
}
