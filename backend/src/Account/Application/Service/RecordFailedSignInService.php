<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\LoginFailureRepository;
use App\Account\Domain\SignInSource;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Domain\SecurityEventType;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @responsibility Counts a failed sign-in against its source address, locking the source or the account at the limit.
 *
 * Two counts, because they answer two different attackers (ADR-0050). The count per account AND
 * source address locks the source after five failures, doubling from a minute to an hour: whoever
 * keeps guessing from one place locks only that place, so knowing a username is no longer enough
 * to keep its owner out. The count per account over the last hour is the ceiling for guessing that
 * is spread over many sources, and locks the account for everyone when fifty failures are reached;
 * no single source can get there, as its own lock stops it at about ten an hour.
 *
 * Both counts are moved by the database, so failures that arrive together are all counted (ADR-0049).
 */
final readonly class RecordFailedSignInService
{
    /** Failures from one source before it starts locking. */
    private const int SOURCE_THRESHOLD = 5;

    /** Doubling from 1 minute: 1, 2, 4, 8… capped below. */
    private const int BASE_LOCK_SECONDS = 60;

    private const int MAX_LOCK_SECONDS = 3600;

    /** Failures across all sources, in one hour, that lock the account. */
    private const int ACCOUNT_CEILING = 50;

    private const int ACCOUNT_WINDOW_SECONDS = 3600;

    public function __construct(
        private UserRepository $users,
        private LoginFailureRepository $failures,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Exponential backoff, so guessing gets slower rather than merely bounded.
     *
     * A fixed lockout window lets an attacker sustain a steady guess rate indefinitely;
     * doubling makes a sustained campaign impractical while a user who mistypes twice notices
     * nothing. The cap stops a forgotten account being locked for weeks.
     */
    public function __invoke(User $user, SignInSource $source, DateTimeImmutable $now): void
    {
        // The counts come back from the increments, so they are the true numbers even when several
        // requests fail at once; the locks are computed from them, not from a copy read before.
        $fromSource = $this->failures->recordFailure($user->id(), $source, $now);
        $ofAccount = $this->users->recordFailedLogin($user->id(), $now, self::ACCOUNT_WINDOW_SECONDS);

        $sourceLockedUntil = null;

        if ($fromSource >= self::SOURCE_THRESHOLD) {
            $seconds = min(
                self::BASE_LOCK_SECONDS * (2 ** min($fromSource - self::SOURCE_THRESHOLD, 16)),
                self::MAX_LOCK_SECONDS,
            );
            $sourceLockedUntil = $now->modify(\sprintf('+%d seconds', $seconds));
            $this->failures->lockUntil($user->id(), $source, $sourceLockedUntil);
        }

        $accountLockedUntil = null;

        if ($ofAccount->inWindow >= self::ACCOUNT_CEILING) {
            // Until the hour the failures were counted in is over: the count then starts again.
            $accountLockedUntil = $ofAccount->windowStartedAt->modify(\sprintf('+%d seconds', self::ACCOUNT_WINDOW_SECONDS));
            $this->users->lockUntil($user->id(), $accountLockedUntil);
        }

        // The columns were written behind the entity's back; bring its copy in line.
        $this->em->refresh($user);

        $this->audit->record(SecurityEventType::LoginFailed, $user->id(), [
            'reason' => 'bad_password',
            'failedAttempts' => $fromSource,
        ]);

        if (null !== $sourceLockedUntil) {
            $this->audit->record(SecurityEventType::AccountLocked, $user->id(), [
                'scope' => 'source',
                'lockedUntil' => $sourceLockedUntil->format(\DATE_ATOM),
                'failedAttempts' => $fromSource,
            ]);
        }

        if (null !== $accountLockedUntil) {
            $this->audit->record(SecurityEventType::AccountLocked, $user->id(), [
                'scope' => 'account',
                'lockedUntil' => $accountLockedUntil->format(\DATE_ATOM),
                'failedAttempts' => $ofAccount->inWindow,
            ]);
        }
    }
}
