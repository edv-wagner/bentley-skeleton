<?php

declare(strict_types=1);

namespace App\Tests\Unit\Acl;

use App\Acl\Application\AclCache;
use App\Acl\Application\PermissionResolver;
use App\Acl\Domain\AclEffect;
use App\Acl\Domain\AclEntry;
use App\Acl\Domain\AclSubjectType;
use App\Acl\Domain\Permission;
use App\Acl\Domain\SubjectSet;
use App\Tests\Unit\Acl\Double\FixedClock;
use App\Tests\Unit\Acl\Double\InMemoryAclEntryRepository;
use App\Tests\Unit\Acl\Double\Note;
use App\Tests\Unit\Acl\Double\StubAclVersionProvider;
use App\Tests\Unit\Acl\Double\StubRoleRepository;
use App\Tests\Unit\Acl\Double\StubSubjectRepository;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

/**
 * A cached decision does not outlive the entry that made it (ADR-0049).
 *
 * The cache is keyed by `acl_version` and lives for five minutes, and the resolver ignores an
 * entry whose `expiresAt` has passed. Nothing connected the two: a decision computed from an
 * entry that expired a minute later was served from the cache for the remaining four, so a
 * time-boxed grant (a contractor, an escalation) outlasted the time box by up to the TTL, and a
 * time-boxed DENY outlasted it just the same.
 */
#[CoversClass(AclCache::class)]
#[CoversClass(PermissionResolver::class)]
final class AclCacheLifetimeTest extends TestCase
{
    private const string PERMISSION = 'note.read';

    private InMemoryAclEntryRepository $entries;
    private FixedClock $appClock;
    private MockClock $poolClock;
    private AclCache $cache;
    private PermissionResolver $resolver;
    private Uuid $userId;
    private Permission $permission;

    protected function setUp(): void
    {
        $this->entries = new InMemoryAclEntryRepository();
        $this->appClock = new FixedClock();
        // The pool judges expiry by its own clock; both are set to the same instants.
        $this->poolClock = new MockClock('2026-01-01T12:00:00+00:00');
        $this->userId = Uuid::v7();
        $this->permission = new Permission(self::PERMISSION, $this->appClock->now());

        $subjects = new StubSubjectRepository();
        $subjects->define(new SubjectSet($this->userId));

        $this->cache = new AclCache(
            new ArrayAdapter(0, true, 0, 0, $this->poolClock),
            new StubAclVersionProvider(),
            $this->appClock,
        );
        $this->resolver = new PermissionResolver(
            $this->entries,
            new StubRoleRepository(),
            $subjects,
            $this->appClock,
            $this->cache,
        );
    }

    public function testAGrantStopsApplyingWhenItExpiresNotWhenTheCacheDoes(): void
    {
        $note = new Note();
        $this->grant($note, AclEffect::Allow, new DateTimeImmutable('2026-01-01T12:01:00+00:00'));

        self::assertTrue($this->resolver->isGranted($this->userId, self::PERMISSION, $note), 'Precondition: granted inside the time box.');

        $this->advanceTo('2026-01-01T12:01:01+00:00');

        self::assertFalse(
            $this->resolver->isGranted($this->userId, self::PERMISSION, $note),
            'a decision cached from a time-boxed grant is still served after the grant expired',
        );
    }

    public function testADenyStopsApplyingWhenItExpiresNotWhenTheCacheDoes(): void
    {
        $note = new Note();
        $this->grant(null, AclEffect::Allow, null);
        $this->grant($note, AclEffect::Deny, new DateTimeImmutable('2026-01-01T12:01:00+00:00'));

        self::assertFalse($this->resolver->isGranted($this->userId, self::PERMISSION, $note), 'Precondition: refused inside the time box.');

        $this->advanceTo('2026-01-01T12:01:01+00:00');

        self::assertTrue(
            $this->resolver->isGranted($this->userId, self::PERMISSION, $note),
            'a decision cached from a time-boxed deny is still served after the deny expired',
        );
    }

    public function testADecisionStillCachesWhileTheEntryHasTimeLeft(): void
    {
        $note = new Note();
        $this->grant($note, AclEffect::Allow, new DateTimeImmutable('2026-01-01T12:01:00+00:00'));
        self::assertTrue($this->resolver->isGranted($this->userId, self::PERMISSION, $note));

        // Revoke behind the cache's back: only the cache can still answer "granted".
        $this->entries->remove($this->entries->findForResource(Note::class, $note->id())[0]);
        $this->advanceTo('2026-01-01T12:00:30+00:00');

        self::assertTrue(
            $this->resolver->isGranted($this->userId, self::PERMISSION, $note),
            'the cap must shorten the lifetime of a decision, not switch caching off',
        );
    }

    public function testADecisionFromEntriesThatNeverExpireKeepsTheFullLifetime(): void
    {
        $note = new Note();
        $this->grant($note, AclEffect::Allow, null);
        self::assertTrue($this->resolver->isGranted($this->userId, self::PERMISSION, $note));

        $this->entries->remove($this->entries->findForResource(Note::class, $note->id())[0]);
        $this->advanceTo('2026-01-01T12:04:59+00:00');

        self::assertTrue($this->resolver->isGranted($this->userId, self::PERMISSION, $note), 'inside the five minute lifetime');

        $this->advanceTo('2026-01-01T12:05:01+00:00');

        self::assertFalse($this->resolver->isGranted($this->userId, self::PERMISSION, $note), 'past it');
    }

    private function advanceTo(string $moment): void
    {
        $this->appClock->travelTo($moment);
        $this->poolClock->modify($moment);
        // The next request: nothing memoised.
        $this->cache->forgetRequestScope();
    }

    private function grant(?Note $note, AclEffect $effect, ?DateTimeImmutable $expiresAt): void
    {
        $this->entries->add(new AclEntry(
            AclSubjectType::User,
            $this->userId,
            Note::class,
            $note?->id(),
            $this->permission,
            $effect,
            $this->appClock->now(),
            $expiresAt,
        ));
    }
}
