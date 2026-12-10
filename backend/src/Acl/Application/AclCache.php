<?php

declare(strict_types=1);

namespace App\Acl\Application;

use App\Acl\Domain\PermissionDecision;
use App\Shared\Application\AclVersionProvider;
use App\Shared\Domain\Clock;
use DateTimeImmutable;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @responsibility Caches permission decisions under a key that a grant change invalidates.
 *
 * Two layers, for two different problems:
 *
 *   - **Per-request memoisation.** A page rendering fifty rows asks the same class-level
 *     question fifty times. This is a plain array and it removes almost all of the load.
 *   - **Redis, keyed by the user's acl_version.** Survives between requests.
 *
 * The version is the whole trick (ADR-0011). Bumping `user.acl_version` changes every key
 * that user has, so a grant change orphans the old entries atomically — nothing is
 * enumerated, nothing is deleted, and a concurrent reader either finds the old key (and
 * recomputes) or the new one. There is no window in which a stale permission is served, and
 * no invalidation sweep to get wrong.
 *
 * The version cannot see time. A decision made from an entry that expires in a minute would be
 * served for the remaining four, so a time-boxed grant (or a time-boxed DENY) outlasted its time
 * box by up to the TTL. Each decision therefore carries the instant its earliest live entry
 * expires, and is cached no longer than that (ADR-0049).
 *
 * Deliberately not cached: `explain()`. An explanation of a cached decision would describe
 * whenever the cache was filled, which is exactly the confusion it exists to clear up.
 */
final class AclCache
{
    /** @var array<string, bool> */
    private array $memo = [];

    public function __construct(
        private readonly CacheInterface&CacheItemPoolInterface $aclCache,
        private readonly AclVersionProvider $versions,
        private readonly Clock $clock,
        private readonly int $ttlSeconds = 300,
    ) {
    }

    /**
     * @param callable(): PermissionDecision $compute
     */
    public function remember(Uuid $userId, string $permission, object|string|null $resource, callable $compute): bool
    {
        $key = $this->key($userId, $permission, $resource);

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $value = $this->aclCache->get($key, function (ItemInterface $item) use ($compute): bool {
            $decision = $compute();

            $this->limitLifetime($item, $decision->validUntil);

            return $decision->granted;
        });

        return $this->memo[$key] = $value;
    }

    /**
     * Drop this request's memo.
     *
     * Needed after a grant changes within the same request — an admin granting a permission
     * and then rendering the result would otherwise see the pre-grant answer it memoised
     * moments earlier.
     */
    public function forgetRequestScope(): void
    {
        $this->memo = [];
    }

    /**
     * The TTL, or the moment the decision stops being true, whichever comes first.
     *
     * An entry that expires within the TTL ends the lifetime exactly there; one that is already
     * gone by the time this runs leaves nothing worth keeping, and a lifetime in the past stores
     * nothing.
     */
    private function limitLifetime(ItemInterface $item, ?DateTimeImmutable $validUntil): void
    {
        $item->expiresAfter($this->ttlSeconds);

        if (null === $validUntil) {
            return;
        }

        $byTtl = $this->clock->now()->modify(\sprintf('+%d seconds', $this->ttlSeconds));

        if ($validUntil < $byTtl) {
            $item->expiresAt($validUntil);
        }
    }

    private function objectKey(object $resource): string
    {
        $id = method_exists($resource, 'id') ? $resource->id() : null;

        return $resource::class.':'.($id instanceof Uuid ? $id->toRfc4122() : 'unknown');
    }

    private function key(Uuid $userId, string $permission, object|string|null $resource): string
    {
        // Three distinct shapes, three distinct keys. A class-level answer must never be
        // served for an object-level question, or a grant on one record would appear to cover
        // every record of that type.
        $resourcePart = match (true) {
            null === $resource => 'any',
            \is_string($resource) => 'class:'.$resource,
            default => $this->objectKey($resource),
        };

        // The version sits in the key rather than being used to purge entries.
        return \sprintf(
            'acl.%s.v%d.%s.%s',
            $userId->toRfc4122(),
            $this->versions->versionFor($userId),
            // PSR-6 forbids {}()/\@: in keys, and a resource class is full of backslashes.
            hash('xxh128', $permission),
            hash('xxh128', $resourcePart),
        );
    }
}
