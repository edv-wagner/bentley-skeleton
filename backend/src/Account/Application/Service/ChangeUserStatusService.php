<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserStatus;
use App\Acl\Application\AclFacade;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Moves a user account to a new administrative status.
 *
 * One service rather than separate suspend/reinstate ones: "suspends or reinstates" is a
 * single topic with two directions, and splitting it would duplicate the guards below.
 *
 * Suspension revokes every session as well as blocking the next sign-in. Leaving them open
 * would mean a suspended user keeps working until their access token expires, which is up to
 * ten minutes of access somebody just decided to withdraw. The access tokens are refused at the
 * authenticator, both because the account can no longer sign in and because of the revocation
 * marker (ADR-0048), so the end is immediate.
 *
 * Suspending the last active super administrator is refused: nobody could reinstate them, and
 * the installer will not create a replacement once any account exists (ADR-0047).
 */
final readonly class ChangeUserStatusService
{
    public function __construct(
        private LoadAdministeredUserService $loadUser,
        private AclFacade $acl,
        private RevokeAllSessionsService $revokeSessions,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, UserStatus $status, Uuid $changedBy): User
    {
        // One transaction: the last-super-administrator check holds a lock until it ends, so the
        // check and the suspension it permits cannot interleave with another one (ADR-0049).
        return Atomically::run($this->em, fn (): User => $this->change($userId, $status, $changedBy));
    }

    private function change(Uuid $userId, UserStatus $status, Uuid $changedBy): User
    {
        $user = ($this->loadUser)($userId, $changedBy, 'user.update');

        if ($userId->equals($changedBy)) {
            throw AccountException::cannotChangeOwnStatus();
        }

        if (UserStatus::Anonymised === $user->status()) {
            throw AccountException::accountIsAnonymised();
        }

        if (UserStatus::Suspended === $status) {
            $this->acl->refuseDeactivatingLastSuperAdmin($userId);
        }

        match ($status) {
            UserStatus::Suspended => $user->suspend(),
            UserStatus::Active => $user->reinstate(),
            // Neither is an administrative destination: PendingVerification is where an
            // account starts, and Anonymised is what erasure produces.
            default => throw AccountException::statusNotSettable($status->value),
        };

        $this->em->flush();

        $revoked = UserStatus::Suspended === $status ? ($this->revokeSessions)($userId, $changedBy) : 0;

        $this->audit->record(SecurityEventType::AdminDataAccessed, $changedBy, [
            'action' => 'change_status',
            'subjectId' => $userId->toRfc4122(),
            'status' => $status->value,
            'sessionsRevoked' => $revoked,
        ]);

        return $user;
    }
}
