<?php

declare(strict_types=1);

namespace App\Audit\Application\Service;

use App\Account\Application\AccountFacade;
use App\Acl\Application\AclFacade;
use App\Audit\Domain\EraseRefused;
use App\Shared\Application\Atomically;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Anonymises another person's account at an administrator's request.
 *
 * Separate from ErasePersonalDataService, which it delegates to, because the guard is
 * different rather than the erasure: a person erasing their own account is exercising a right,
 * an administrator erasing someone else's is an irreversible act performed on a third party.
 * The self-erasure endpoint has no reason to carry that check, and this one cannot do without
 * it — an administrator who erases themselves cannot undo it, because the account that held
 * the permission no longer exists.
 *
 * Also bounded by what the administrator holds (ADR-0047): the target must be visible to them
 * for `user.delete` on that one account, must not hold more than they do, and may not be the
 * last active super administrator. Erasure is terminal and the installer will not mint a
 * replacement, so each of those is a one-way door.
 */
final readonly class EraseUserService
{
    public function __construct(
        private ErasePersonalDataService $erase,
        private AccountFacade $accounts,
        private AclFacade $acl,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{erased: bool, sessionsRevoked: int}
     */
    public function __invoke(Uuid $userId, Uuid $erasedBy): array
    {
        // One transaction: the last-super-administrator check holds a lock until it ends, so the
        // check and the erasure it permits cannot interleave with another one (ADR-0049).
        return Atomically::run($this->em, fn (): array => $this->erasure($userId, $erasedBy));
    }

    /**
     * @return array{erased: bool, sessionsRevoked: int}
     */
    private function erasure(Uuid $userId, Uuid $erasedBy): array
    {
        if ($userId->equals($erasedBy)) {
            throw EraseRefused::ownAccount();
        }

        $user = $this->accounts->findById($userId);

        // Object level, because `#[IsGranted('user.delete')]` has no subject and so never reads
        // the entries on this account. Refused as "no such account", as the list shows it.
        if (null === $user || !$this->acl->isGranted($erasedBy, 'user.delete', $user)) {
            throw EraseRefused::noSuchAccount();
        }

        $this->acl->refuseActingOn($erasedBy, $userId);
        $this->acl->refuseDeactivatingLastSuperAdmin($userId);

        return ($this->erase)($userId, $erasedBy);
    }
}
