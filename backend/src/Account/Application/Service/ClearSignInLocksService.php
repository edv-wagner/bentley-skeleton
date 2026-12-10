<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\LoginFailureRepository;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Lifts every sign-in lock on one account, whichever source address it came from.
 *
 * An owner who is refused from their own address while the screen says "not locked" is the
 * situation ADR-0050 created: the lock is per account and source, and clearing only the
 * account-wide one would leave every source lock in force. So the account's lock and counts go,
 * and so does every row of `login_failure` for it, in one transaction under the account's row
 * lock (ADR-0049), so a failure that is being counted at that moment lands before or after the
 * clear and not in between.
 *
 * Bound by the same rules as every administrative write on one account (ADR-0047): the account
 * must be visible to the actor, and the actor must hold what it holds. Lifting a lock is not
 * refused on the actor's own account: it grants nothing the password does not.
 */
final readonly class ClearSignInLocksService
{
    public function __construct(
        private LoadAdministeredUserService $loadUser,
        private UserRepository $users,
        private LoginFailureRepository $failures,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, Uuid $changedBy): void
    {
        Atomically::run($this->em, function () use ($userId, $changedBy): void {
            ($this->loadUser)($userId, $changedBy, 'user.update');

            $user = $this->users->lockById($userId) ?? throw AccountException::noSuchAccount();

            $this->users->clearLock($user->id());
            $sources = $this->failures->clearAllOf($user->id());
            // The columns were written behind the entity's back; bring its copy in line.
            $this->em->refresh($user);

            $this->audit->record(SecurityEventType::SignInLocksCleared, $changedBy, [
                'subjectId' => $user->id()->toRfc4122(),
                'sources' => $sources,
            ]);
        });
    }
}
