<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\MfaRecoveryCodeRepository;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Clears a user's TOTP factor with its recovery codes as an administrator.
 *
 * A full reset: the secret, the recovery codes, and the administrator's requirement all go.
 * The user is back on the ADR-0024 floor — no MFA at all — and an administrator can re-require
 * it afterwards. Every session is revoked (high severity, audited), so no `amr: ['totp']`
 * token outlives the reset.
 *
 * Refused on the administrator's own account: a factor an administrator may strip from
 * themselves is a factor a stolen session may strip, with no second factor and no password to
 * stop it (ADR-0047). The self-service path asks for both.
 *
 * The account row is locked while the factor and its codes are removed and the sessions are
 * revoked, so a recovery code or a TOTP code that is in flight cannot open a session behind the
 * reset (ADR-0049).
 */
final readonly class AdminResetTwoFactorService
{
    public function __construct(
        private LoadAdministeredUserService $loadUser,
        private UserRepository $users,
        private MfaRecoveryCodeRepository $recoveryCodes,
        private RevokeAllSessionsService $revokeAllSessions,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, Uuid $changedBy): void
    {
        Atomically::run($this->em, function () use ($userId, $changedBy): void {
            ($this->loadUser)($userId, $changedBy, 'user.update');

            $user = $this->users->lockById($userId) ?? throw AccountException::noSuchAccount();

            if ($userId->equals($changedBy)) {
                throw AccountException::cannotAdministerOwnAccount();
            }

            $user->clearTotpSecret();
            $user->clearMfaRequirement();
            $this->recoveryCodes->deleteAllForUser($user->id());
            $this->em->flush();

            ($this->revokeAllSessions)($user->id(), $changedBy);

            $this->audit->record(SecurityEventType::MfaResetByAdmin, $changedBy, ['subjectId' => $user->id()->toRfc4122()]);
        });
    }
}
