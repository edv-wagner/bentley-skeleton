<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;
use Symfony\Component\Uid\Uuid;

interface RefreshTokenRepository
{
    public function findByHash(string $tokenHash): ?RefreshToken;

    public function save(RefreshToken $token): void;

    /**
     * Mark a token used, but only if nothing else has used or revoked it first.
     *
     * One conditional UPDATE, so of any number of requests presenting the same token exactly one
     * gets `true`. The check and the write cannot be separated, which is the whole point:
     * reading `isUsed()` and writing afterwards lets two requests both pass the read.
     *
     * @return bool whether THIS call consumed the token
     */
    public function consume(Uuid $id, Uuid $successorId, DateTimeImmutable $now): bool;

    /**
     * Revoke every token descended from one login.
     *
     * The reuse-detection hammer: presenting an already-rotated token kills the whole chain,
     * because we cannot tell the thief from the victim and must assume both.
     *
     * @return int how many were revoked
     */
    public function revokeFamily(Uuid $familyId, DateTimeImmutable $now): int;

    /**
     * When did a login begin its family: the creation time of the oldest token still stored.
     *
     * Null for a family with no tokens left.
     */
    public function startedAtOfFamily(Uuid $familyId): ?DateTimeImmutable;

    /** @return int how many were revoked */
    public function revokeAllForUser(Uuid $userId, DateTimeImmutable $now): int;

    /**
     * Live sessions for the "your devices" screen: one row per family, newest first.
     *
     * @return list<RefreshToken>
     */
    public function findActiveSessionsForUser(Uuid $userId, DateTimeImmutable $now): array;

    public function deleteExpired(DateTimeImmutable $before): int;
}
