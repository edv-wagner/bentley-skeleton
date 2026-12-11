<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;

/**
 * An account's failed sign-ins as the database counted them, right after one more was added.
 *
 * `$total` is every failure since the last success, kept for the administrator's view. `$inWindow`
 * is how many fell in the hour that began at `$windowStartedAt`, which is what the per-account
 * ceiling is measured on (ADR-0050).
 */
final readonly class AccountFailures
{
    public function __construct(
        public int $total,
        public int $inWindow,
        public DateTimeImmutable $windowStartedAt,
    ) {
    }
}
