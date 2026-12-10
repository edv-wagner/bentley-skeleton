<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\Service\RefreshSessionService;
use App\Account\Domain\AccountException;
use App\Account\Domain\RefreshToken;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\ProblemKind;
use App\Shared\Domain\TokenHash;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A refresh for an account that may not sign in is refused BEFORE the token is rotated (ADR-0050).
 *
 * The rotation used to run first and the status check after it, so a refused refresh still
 * consumed the presented token and left a live successor behind. Harmless while the account
 * stayed refused, but a successor that exists is a credential that exists: reinstating the
 * account would have woken it up.
 */
#[CoversClass(RefreshSessionService::class)]
final class RefreshRefusesAnAccountThatCannotSignInBeforeRotatingTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private RefreshSessionService $refresh;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->refresh = $container->get(RefreshSessionService::class);
    }

    public function testASuspendedAccountIsRefusedAndNoSuccessorTokenExists(): void
    {
        ['user' => $user, 'plaintext' => $plaintext] = $this->session();
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET status = :status WHERE id = :id',
            ['status' => 'suspended', 'id' => $user->id()->toRfc4122()],
        );

        try {
            ($this->refresh)($plaintext, '', '203.0.113.9', 'phpunit');
            self::fail('A suspended account refreshed its session.');
        } catch (AccountException $refused) {
            self::assertSame(ProblemKind::Forbidden, $refused->kind());
        }

        $id = $user->id()->toRfc4122();
        self::assertSame(
            1,
            Sql::int($this->em->getConnection(), 'SELECT COUNT(*) FROM refresh_token WHERE user_id = :id', ['id' => $id]),
            'a refused refresh created a successor token',
        );
        self::assertSame(
            1,
            Sql::int($this->em->getConnection(), 'SELECT COUNT(*) FROM refresh_token WHERE user_id = :id AND used_at IS NULL', ['id' => $id]),
            'a refused refresh consumed the presented token',
        );
    }

    public function testAnActiveAccountStillRefreshesAndRotates(): void
    {
        ['user' => $user, 'plaintext' => $plaintext] = $this->session();

        $session = ($this->refresh)($plaintext, '', '203.0.113.9', 'phpunit');

        self::assertNotSame($plaintext, $session->refreshToken);
        self::assertSame(
            2,
            Sql::int($this->em->getConnection(), 'SELECT COUNT(*) FROM refresh_token WHERE user_id = :id', ['id' => $user->id()->toRfc4122()]),
        );
    }

    /**
     * @return array{user: User, plaintext: string}
     */
    private function session(): array
    {
        $now = $this->clock->now();
        $user = new User('refresh-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $now);
        $plaintext = bin2hex(random_bytes(32));

        $this->em->persist($user);
        $this->em->persist(new RefreshToken(TokenHash::of($plaintext)->value, $user, $now, $now->modify('+30 days')));
        $this->em->flush();
        $this->em->clear();

        return ['user' => $user, 'plaintext' => $plaintext];
    }
}
