<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;
use Symfony\Component\Uid\Uuid;

/**
 * The per-source half of the sign-in lockout (ADR-0050).
 *
 * Every write is one statement that the database decides, for the reason the account's own counter
 * is (ADR-0049): requests that fail at the same time each read the same count, and writing back
 * "what I read, plus one" loses all but one of them.
 */
interface LoginFailureRepository
{
    /** Until when this source is locked out of this account, if it still is at `$now`. */
    public function lockedUntil(Uuid $userId, SignInSource $source, DateTimeImmutable $now): ?DateTimeImmutable;

    /**
     * Count one more failure from this source against this account, and return the count after it.
     *
     * Creates the row for a source seen for the first time. The caller bases the lock on the
     * returned number, not on one it read earlier.
     */
    public function recordFailure(Uuid $userId, SignInSource $source, DateTimeImmutable $now): int;

    /** Lock this source out of this account until `$until`, never shortening a lock that runs longer. */
    public function lockUntil(Uuid $userId, SignInSource $source, DateTimeImmutable $until): void;

    /** The source proved the password: its count and lock go. */
    public function clear(Uuid $userId, SignInSource $source): void;

    /**
     * The sources that are locked out of this account at `$now`, the longest lock first.
     *
     * @return list<SourceLock>
     */
    public function activeLocksOf(Uuid $userId, DateTimeImmutable $now, int $limit): array;

    /**
     * Forget every source's count and lock for this account.
     *
     * @return int how many sources had a row
     */
    public function clearAllOf(Uuid $userId): int;

    /**
     * Remove the counts that nobody has added to since `$cutoff` and that are not locked at `$now`.
     *
     * The retention job's one statement. A row that is still locked stays, whatever its age.
     *
     * @return int how many rows were removed
     */
    public function deleteQuietSince(DateTimeImmutable $cutoff, DateTimeImmutable $now): int;
}
