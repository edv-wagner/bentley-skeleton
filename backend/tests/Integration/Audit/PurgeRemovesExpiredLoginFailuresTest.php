<?php

declare(strict_types=1);

namespace App\Tests\Integration\Audit;

use App\Account\Domain\User;
use App\Shared\Domain\Clock;
use App\Tests\Support\Sql;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The retention job removes the per-source failure counts that have gone quiet (ADR-0050, ADR-0054).
 *
 * A row of `login_failure` is created by the first failure from a source and removed by that
 * source's first success. A source that fails and never signs in keeps its row for ever, as
 * a digest of an address next to an account. The same command that purges expired tokens
 * (`app:gdpr:purge`) is what an operator already schedules, so it is the one that does this.
 */
#[CoversNothing]
final class PurgeRemovesExpiredLoginFailuresTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private KernelInterface $bootedKernel;

    protected function setUp(): void
    {
        $this->bootedKernel = self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
    }

    public function testACountWhoseLastFailureIsOlderThanTheRetentionIsRemoved(): void
    {
        $user = $this->user();
        $this->failure($user, 'quiet-for-two-days', updatedAgo: '-48 hours');

        $this->purge();

        self::assertSame(0, $this->rowsOf($user), 'A count nobody has added to for two days is expired.');
    }

    public function testACountWithAFailureInsideTheRetentionIsKept(): void
    {
        $user = $this->user();
        $this->failure($user, 'failed-an-hour-ago', updatedAgo: '-1 hour');

        $this->purge();

        self::assertSame(1, $this->rowsOf($user), 'A live count is the memory the backoff works from.');
    }

    public function testACountThatIsStillLockedIsKeptWhateverItsAge(): void
    {
        $user = $this->user();
        $this->failure($user, 'locked-source', updatedAgo: '-48 hours', lockedFor: '+10 minutes');

        $this->purge();

        self::assertSame(1, $this->rowsOf($user), 'Deleting a live lock would let the source guess again at once.');
    }

    public function testOnlyTheExpiredRowsOfAnAccountGo(): void
    {
        $user = $this->user();
        $this->failure($user, 'old', updatedAgo: '-72 hours');
        $this->failure($user, 'recent', updatedAgo: '-2 hours');
        $this->failure($user, 'fresh', updatedAgo: '-1 minute');

        $this->purge();

        self::assertSame(['fresh', 'recent'], $this->sourcesOf($user));
    }

    public function testTheCommandReportsHowManyCountsItRemoved(): void
    {
        $user = $this->user();
        $this->failure($user, 'one', updatedAgo: '-48 hours');
        $this->failure($user, 'two', updatedAgo: '-49 hours');

        $output = $this->purge();

        self::assertStringContainsString('2 expired sign-in failure count(s)', $output);
    }

    private function purge(): string
    {
        $command = (new Application($this->bootedKernel))->find('app:gdpr:purge');
        $tester = new CommandTester($command);
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function user(): User
    {
        $user = new User('retention-'.bin2hex(random_bytes(5)), 'the-password', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function failure(User $user, string $source, string $updatedAgo, ?string $lockedFor = null): void
    {
        $now = $this->clock->now();

        $this->em->getConnection()->executeStatement(
            'INSERT INTO login_failure (id, user_id, source, failed_count, locked_until, updated_at)'
            .' VALUES (:id, :user, :source, 3, :locked, :updated)',
            [
                'id' => Uuid::v7()->toRfc4122(),
                'user' => $user->id()->toRfc4122(),
                'source' => $source,
                'locked' => null === $lockedFor ? null : $now->modify($lockedFor),
                'updated' => $now->modify($updatedAgo),
            ],
            ['locked' => Types::DATETIME_IMMUTABLE, 'updated' => Types::DATETIME_IMMUTABLE],
        );
    }

    private function rowsOf(User $user): int
    {
        return Sql::int($this->em->getConnection(), 'SELECT COUNT(*) FROM login_failure WHERE user_id = :id', ['id' => $user->id()->toRfc4122()]);
    }

    /**
     * @return list<string>
     */
    private function sourcesOf(User $user): array
    {
        /** @var list<string> $sources */
        $sources = $this->em->getConnection()->fetchFirstColumn(
            'SELECT source FROM login_failure WHERE user_id = :id ORDER BY source',
            ['id' => $user->id()->toRfc4122()],
        );

        return $sources;
    }
}
