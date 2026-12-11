<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\LoginFailureRepository;
use App\Shared\Domain\Clock;

/**
 * @responsibility Removes the per-source failed sign-in counts whose last failure is older than the retention period.
 *
 * A row of `login_failure` is created by the first failure from a source and removed by that
 * source's first success (ADR-0050). A source that fails and then goes away, which is most of the
 * sources that ever fail, never succeeds, so its row would stay for as long as the account does.
 * The row is a digest of the address next to an account, so keeping it has a cost and no use.
 *
 * What the row is for is the memory of the backoff: a source that keeps failing doubles its lock
 * from a minute to an hour on the count. That memory has to outlast the longest lock, or a source
 * that waits one hour would start from a count of one again and guess five more times for every
 * hour it keeps; so the retention is a day, not an hour. A row that is still locked is never
 * removed, whatever its age (ADR-0054).
 */
final readonly class PurgeExpiredLoginFailuresService
{
    /** Longer than the longest lock (an hour), so a source cannot shed its count by waiting it out. */
    public const string RETENTION = '24 hours';

    public function __construct(
        private LoginFailureRepository $failures,
        private Clock $clock,
    ) {
    }

    /**
     * @return int how many counts were removed
     */
    public function __invoke(): int
    {
        $now = $this->clock->now();

        return $this->failures->deleteQuietSince($now->modify('-'.self::RETENTION), $now);
    }
}
