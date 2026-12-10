<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;
use Symfony\Component\Uid\Uuid;

interface UserRepository
{
    public function findById(Uuid $id): ?User;

    /**
     * The account, re-read from the database and locked until the surrounding transaction ends.
     *
     * Everything that decides whether a session may exist (opening one, renewing one, ending
     * all of them, changing the credentials they were opened with) takes this lock first, so
     * those decisions happen one after the other and each sees what the last one committed
     * (ADR-0049). The state is refreshed rather than trusted: a copy loaded before the lock was
     * granted is exactly the stale view the lock exists to replace.
     *
     * Must be called inside a transaction; there is nothing to hold a lock otherwise.
     */
    public function lockById(Uuid $id): ?User;

    /** Case-insensitive by virtue of the citext column, not by lowercasing here. */
    public function findByUsername(string $username): ?User;

    /**
     * Count one more failed sign-in for the account and return its counts after it.
     *
     * Incremented in the database, not in the entity: requests that fail at the same time each
     * read the same value, and writing "the value I read, plus one" back loses all but one of
     * them (ADR-0049). The same statement keeps the count of the current window, which starts
     * afresh once `$windowSeconds` have passed since it began. The caller bases the lock on the
     * returned numbers, not on what it read.
     */
    public function recordFailedLogin(Uuid $id, DateTimeImmutable $now, int $windowSeconds): AccountFailures;

    /**
     * Lock the account until `$until`, never shortening a lock that already runs longer.
     *
     * Two failures that complete together compute different locks from their different counts;
     * whichever is written last must not leave the shorter one in place.
     */
    public function lockUntil(Uuid $id, DateTimeImmutable $until): void;

    /**
     * Lift the account-wide lock and start its failure counts again from nothing.
     *
     * What an administrator does when an owner is locked out. The per-source locks are the
     * {@see LoginFailureRepository}'s.
     */
    public function clearLock(Uuid $id): void;

    /**
     * Record that a code for TOTP time step `$step` was accepted, if no code for this step or a
     * later one has been.
     *
     * One conditional UPDATE, so of any number of requests presenting the same code exactly one
     * gets `true`: a read of the stored step followed by a write would let two of them both pass.
     *
     * @return bool whether THIS call moved the step, that is, whether the code was fresh
     */
    public function advanceTotpTimestep(Uuid $id, int $step): bool;

    public function existsByUsername(string $username): bool;

    public function save(User $user): void;

    /** @return list<User> */
    public function findAllPaginated(int $offset, int $limit): array;

    public function countAll(): int;
}
