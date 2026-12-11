<?php

declare(strict_types=1);

namespace App\Audit\Application\Service;

use App\Account\Application\AccountFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\DomainProblem;
use App\Shared\Domain\ReauthenticationPurpose;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Anonymises the caller's own account once they have re-confirmed their credentials.
 *
 * Erasure is the one thing a stolen session must not be able to do on its own: it cannot be
 * undone, and it destroys the credentials the owner would need to take the account back. So the
 * current password and, when a second factor is enrolled, a fresh code from it are checked first
 * (ADR-0052). Separate from {@see ErasePersonalDataService}, which an administrator also uses
 * on someone else's account, where the owner's secrets are not the question.
 */
final readonly class EraseOwnAccountService
{
    public function __construct(
        private AccountFacade $accounts,
        private ErasePersonalDataService $erase,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{erased: bool, sessionsRevoked: int}
     */
    public function __invoke(Uuid $userId, string $password, ?string $code): array
    {
        // One transaction: the code spent by the check is not spent for an erasure that did not
        // happen, and the check is not separable from what it permits. A refusal is returned out of
        // it and thrown here, because thrown inside it would roll back the event that records the
        // failed attempt (ADR-0054); the check writes nothing but that event before it refuses.
        $outcome = Atomically::run($this->em, function () use ($userId, $password, $code): array|DomainProblem {
            $refusal = $this->accounts->confirmIdentity($userId, $password, $code, ReauthenticationPurpose::EraseAccount);

            return $refusal ?? ($this->erase)($userId);
        });

        if ($outcome instanceof DomainProblem) {
            throw $outcome;
        }

        return $outcome;
    }
}
