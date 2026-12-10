<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;

/**
 * One source address's lock on one account, as an administrator is shown it (ADR-0054).
 *
 * The source is only a short prefix of the digest the lockout table stores, so the person who
 * reads it can tell two locks apart and a support request can quote it, and cannot read an
 * address out of it: 24 bits of a SHA-256 leave about 256 addresses of the IPv4 space for every
 * prefix, where the whole digest leaves one.
 */
final readonly class SourceLock
{
    /** Hex characters of the digest that leave the server. */
    public const int PREFIX_LENGTH = 6;

    public function __construct(
        public string $sourcePrefix,
        public int $failedCount,
        public DateTimeImmutable $lockedUntil,
    ) {
    }

    public static function of(string $sourceKey, int $failedCount, DateTimeImmutable $lockedUntil): self
    {
        return new self(substr($sourceKey, 0, self::PREFIX_LENGTH), $failedCount, $lockedUntil);
    }
}
