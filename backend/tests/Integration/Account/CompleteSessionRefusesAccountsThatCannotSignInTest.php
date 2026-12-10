<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\Service\CompleteSessionService;
use App\Account\Domain\AccountException;
use App\Account\Domain\RefreshToken;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\ProblemKind;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The shared tail of every login path will not mint a session for an account that cannot sign in.
 *
 * Password login checks the status itself, but the second-factor paths do not: they hold a
 * challenge token from before an administrator suspended the account, and a code. The challenge
 * is now refused at the authenticator (ADR-0048), so this can no longer be reached over HTTP,
 * which is exactly why it is asserted at the service: the check is the second line, and a
 * second line nobody can trigger from outside is the one that rots unnoticed.
 */
#[CoversClass(CompleteSessionService::class)]
final class CompleteSessionRefusesAccountsThatCannotSignInTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private CompleteSessionService $completeSession;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->completeSession = $container->get(CompleteSessionService::class);
    }

    public function testASuspendedAccountGetsNoSession(): void
    {
        $user = $this->user('suspended');
        $user->suspend();
        $this->em->flush();

        try {
            ($this->completeSession)($user, ['totp'], '203.0.113.7', 'phpunit');
            self::fail('A session was minted for a suspended account.');
        } catch (AccountException $refusal) {
            self::assertSame(ProblemKind::Forbidden, $refusal->kind());
        }

        self::assertSame(
            0,
            $this->em->getRepository(RefreshToken::class)->count(['user' => $user]),
            'a refused session must not leave a refresh family behind',
        );
    }

    public function testAnAnonymisedAccountGetsNoSession(): void
    {
        $user = $this->user('erased');
        $user->anonymise('erased-'.bin2hex(random_bytes(4)), $this->clock->now());
        $this->em->flush();

        $this->expectException(AccountException::class);

        ($this->completeSession)($user, [], null, null);
    }

    public function testAnActiveAccountStillGetsASession(): void
    {
        $session = ($this->completeSession)($this->user('active'), ['totp'], null, null);

        self::assertNotSame('', $session->accessToken);
        self::assertNotSame('', $session->refreshToken);
    }

    private function user(string $label): User
    {
        $user = new User($label.'-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
