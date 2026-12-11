<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Account\Domain\User;
use App\Account\Infrastructure\UserAclVersionProvider;
use App\Shared\Application\AclVersionProvider;
use App\Shared\Domain\Clock;
use App\Tests\Support\RaceWindow;
use App\Tests\Support\Sql;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Every bump of a user's `acl_version` counts, however many happen at once (ADR-0050).
 *
 * The bump read the version into the entity, incremented it in PHP and wrote the absolute value
 * back, so two bumps that read the same version both wrote the same next one. The cache is keyed
 * by that version, so a lost bump is a change in permissions that did not move the key a second
 * time: a decision cached between the two changes is served after the second.
 */
#[CoversClass(UserAclVersionProvider::class)]
final class AclVersionBumpIsAtomicTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Clock $clock;
    private AclVersionProvider $versions;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->clock = $container->get(Clock::class);
        $this->versions = $container->get(AclVersionProvider::class);
    }

    protected function tearDown(): void
    {
        RaceWindow::disarmAll();
        parent::tearDown();
    }

    /** Another change to the same user bumps the version after this bump has read it and before it writes. */
    public function testTwoConcurrentBumpsAreBothCounted(): void
    {
        $user = $this->user();
        $before = $this->versionInDatabase($user);

        $window = RaceWindow::beforeStatement('/^UPDATE "user" SET acl_version/', function () use ($user): void {
            $this->em->getConnection()->executeStatement(
                'UPDATE "user" SET acl_version = acl_version + 1 WHERE id = :id',
                ['id' => $user->id()->toRfc4122()],
            );
        });

        $this->versions->bumpAll([$user->id()]);

        self::assertTrue($window->fired(), 'The race window never opened: the provider never wrote the version.');
        self::assertSame(
            $before + 2,
            $this->versionInDatabase($user),
            'acl_version moved by less than the number of bumps: a concurrent bump was lost',
        );
    }

    public function testTheVersionTheProviderReportsIsTheOneInTheDatabaseAfterABump(): void
    {
        $user = $this->user();

        // Memoised before the bump, as every permission check in a request does.
        self::assertSame($this->versionInDatabase($user), $this->versions->versionFor($user->id()));

        $this->versions->bumpAll([$user->id()]);
        $this->versions->bumpAll([$user->id()]);

        self::assertSame(
            $this->versionInDatabase($user),
            $this->versions->versionFor($user->id()),
            'the cache key would be built from a version other than the stored one',
        );
    }

    public function testABumpOfAnUnknownUserIsIgnoredAndTheOthersStillCount(): void
    {
        $user = $this->user();
        $before = $this->versionInDatabase($user);

        $this->versions->bumpAll([Uuid::v7(), $user->id()]);

        self::assertSame($before + 1, $this->versionInDatabase($user));
    }

    public function testAPendingChangeToTheSameUserIsNotLostByTheBump(): void
    {
        $user = $this->user();
        $managed = $this->em->find(User::class, $user->id());
        \assert($managed instanceof User);
        $managed->changeUsername('renamed-'.bin2hex(random_bytes(3)));

        $this->versions->bumpAll([$user->id()]);

        self::assertSame(
            $managed->username(),
            $this->em->getConnection()->fetchOne('SELECT username FROM "user" WHERE id = :id', ['id' => $user->id()->toRfc4122()]),
            'the bump discarded an unflushed change to the same row',
        );
    }

    private function user(): User
    {
        $user = new User('acl-version-'.bin2hex(random_bytes(5)), 'not-a-real-hash', $this->clock->now());
        $this->em->persist($user);
        $this->em->flush();
        $this->em->clear();

        return $user;
    }

    private function versionInDatabase(User $user): int
    {
        return Sql::int($this->em->getConnection(), 'SELECT acl_version FROM "user" WHERE id = :id', ['id' => $user->id()->toRfc4122()]);
    }
}
