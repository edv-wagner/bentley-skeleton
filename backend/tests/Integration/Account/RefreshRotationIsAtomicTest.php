<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Application\Service\RotateRefreshTokenService;
use App\Account\Domain\AccountException;
use App\Account\Domain\RefreshToken;
use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecurityEventType;
use App\Shared\Domain\TokenHash;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A refresh token is consumed by one request, however many present it at once (ADR-0002, ADR-0049).
 *
 * Rotation used to read the token, test `isUsed()` in PHP and write a successor, so two requests
 * that both read it before either wrote both passed the test and both minted a successor: reuse
 * detection, whose whole purpose is to notice exactly this, never ran. Each test holds a second
 * request in that gap with {@see RaceWindow}, so the loser's view is stale in the way a real
 * loser's is.
 */
#[CoversClass(RotateRefreshTokenService::class)]
final class RefreshRotationIsAtomicTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private RotateRefreshTokenService $rotate;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->rotate = $container->get(RotateRefreshTokenService::class);
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    /**
     * Two requests present the same token. The first commits its rotation after the second has
     * already read the token as unused.
     */
    public function testTheSameRefreshTokenNeverProducesTwoSuccessors(): void
    {
        ['user' => $user, 'token' => $token, 'plaintext' => $plaintext] = $this->session();

        $window = RaceWindow::afterNextLoadOf($this->em, RefreshToken::class, function () use ($token, $user): void {
            $this->commitAWinningRotation($token, $user);
        });

        $refused = $this->rotationIsRefused($plaintext);

        self::assertTrue($window->fired(), 'The race window never opened: the service did not read the token.');
        self::assertSame(
            1,
            $this->scalar('SELECT COUNT(*) FROM refresh_token WHERE parent_id = :id', ['id' => $token->id()->toRfc4122()]),
            'the same refresh token produced two successors',
        );
        self::assertTrue($refused, 'the loser of the race must be refused, not handed a second successor');
        self::assertSame(
            0,
            $this->liveTokens($user),
            'a token presented twice is reuse: the whole family, the winner\'s successor included, must be revoked',
        );
        self::assertSame(
            1,
            $this->scalar(
                'SELECT COUNT(*) FROM security_event WHERE type = :type AND actor_id = :actor',
                ['type' => SecurityEventType::RefreshTokenReuse->value, 'actor' => $user->id()->toRfc4122()],
            ),
            'the reuse must be recorded',
        );
    }

    /**
     * A rotation reads the token, then "sign out everywhere" commits, then the rotation writes.
     * The successor must not come to life after the revocation.
     */
    public function testARotationInFlightDuringRevokeAllLeavesNoLiveToken(): void
    {
        ['user' => $user, 'plaintext' => $plaintext] = $this->session();

        $window = RaceWindow::afterNextLoadOf($this->em, RefreshToken::class, function () use ($user): void {
            $this->commitARevokeAll($user);
        });

        $refused = $this->rotationIsRefused($plaintext);

        self::assertTrue($window->fired(), 'The race window never opened: the service did not read the token.');
        self::assertSame(
            0,
            $this->liveTokens($user),
            'a successor survived the revocation that was committed while it was being minted',
        );
        self::assertTrue($refused, 'a revoked session must not be handed a successor');
    }

    public function testAnUncontestedRotationStillWorks(): void
    {
        ['user' => $user, 'token' => $token, 'plaintext' => $plaintext] = $this->session();

        $rotated = ($this->rotate)($plaintext, '', '203.0.113.9', 'phpunit');

        self::assertNotSame($plaintext, $rotated['plaintext']);
        self::assertSame($token->familyId()->toRfc4122(), $rotated['token']->familyId()->toRfc4122());
        self::assertSame(1, $this->liveTokens($user));
    }

    // ------------------------------------------------------------------ the competing request

    /** What a request that won the race has committed: the token used, one live successor. */
    private function commitAWinningRotation(RefreshToken $token, User $user): void
    {
        $successor = Uuid::v7()->toRfc4122();
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        $this->em->getConnection()->executeStatement(
            'UPDATE refresh_token SET used_at = :now, replaced_by = :successor WHERE id = :id',
            ['now' => $now, 'successor' => $successor, 'id' => $token->id()->toRfc4122()],
        );
        $this->em->getConnection()->executeStatement(
            'INSERT INTO refresh_token (id, token_hash, family_id, parent_id, expires_at, created_at, ip_address, user_agent, user_id, amr)
             VALUES (:id, :hash, :family, :parent, :expires, :now, NULL, NULL, :user, \'[]\')',
            [
                'id' => $successor,
                'hash' => TokenHash::of(bin2hex(random_bytes(16)))->value,
                'family' => $token->familyId()->toRfc4122(),
                'parent' => $token->id()->toRfc4122(),
                'expires' => $this->clock->now()->modify('+30 days')->format('Y-m-d H:i:s'),
                'now' => $now,
                'user' => $user->id()->toRfc4122(),
            ],
        );
    }

    /** What "sign out everywhere" has committed: every token revoked, the marker moved. */
    private function commitARevokeAll(User $user): void
    {
        $now = $this->clock->now();

        $this->em->getConnection()->executeStatement(
            'UPDATE refresh_token SET revoked_at = :now WHERE user_id = :user AND revoked_at IS NULL',
            ['now' => $now->format('Y-m-d H:i:s'), 'user' => $user->id()->toRfc4122()],
        );
        $this->em->getConnection()->executeStatement(
            'UPDATE "user" SET tokens_valid_after = :after WHERE id = :user',
            ['after' => $now->modify('+1 second')->format('Y-m-d H:i:s'), 'user' => $user->id()->toRfc4122()],
        );
    }

    // ------------------------------------------------------------------ helpers

    private function rotationIsRefused(string $plaintext): bool
    {
        try {
            ($this->rotate)($plaintext, '', '203.0.113.9', 'phpunit');
        } catch (AccountException) {
            return true;
        }

        return false;
    }

    /**
     * @return array{user: User, token: RefreshToken, plaintext: string}
     */
    private function session(): array
    {
        $now = $this->clock->now();
        $user = new User('rotate-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $now);
        $plaintext = bin2hex(random_bytes(32));
        $token = new RefreshToken(TokenHash::of($plaintext)->value, $user, $now, $now->modify('+30 days'));

        $this->em->persist($user);
        $this->em->persist($token);
        $this->em->flush();
        // A request starts with an empty identity map. Without this the service would be handed
        // the very object this test created, and there would be no read for a race to fall after.
        $this->em->clear();

        return ['user' => $user, 'token' => $token, 'plaintext' => $plaintext];
    }

    private function liveTokens(User $user): int
    {
        return $this->scalar(
            'SELECT COUNT(*) FROM refresh_token WHERE user_id = :user AND used_at IS NULL AND revoked_at IS NULL',
            ['user' => $user->id()->toRfc4122()],
        );
    }

    /**
     * @param array<string, string> $params
     */
    private function scalar(string $sql, array $params): int
    {
        return Sql::int($this->em->getConnection(), $sql, $params);
    }
}
