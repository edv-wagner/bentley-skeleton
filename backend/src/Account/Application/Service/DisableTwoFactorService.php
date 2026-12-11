<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\MfaRecoveryCodeRepository;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\ReauthenticationPurpose;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Removes the caller's enrolled TOTP factor with its recovery codes.
 *
 * The administrator's `mfaRequired` policy is left untouched: removing the device is the
 * user's choice, not a relaxation of policy. If the admin still requires MFA, the user must
 * re-enroll. Sessions that authenticated with this factor are revoked, so a stolen token does
 * not keep its `amr: ['totp']` claim for the refresh token's lifetime.
 *
 * Asks for the current password and a fresh code from the factor first (ADR-0052): a stolen
 * session must not be able to take away the thing that was protecting the account.
 *
 * The account row is locked while the factor and its codes are removed, so a recovery code that
 * is in flight cannot open a session behind the removal (ADR-0049).
 */
final readonly class DisableTwoFactorService
{
    public function __construct(
        private UserRepository $users,
        private ConfirmIdentityService $confirmIdentity,
        private MfaRecoveryCodeRepository $recoveryCodes,
        private RevokeAllSessionsService $revokeAllSessions,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, string $password, ?string $code): void
    {
        // A refused confirmation is returned out of the transaction and thrown here: thrown
        // inside, it would roll back the security event that records it (ADR-0054).
        $refusal = Atomically::run($this->em, fn (): ?AccountException => $this->disable($userId, $password, $code));

        if ($refusal instanceof AccountException) {
            throw $refusal;
        }
    }

    private function disable(Uuid $userId, string $password, ?string $code): ?AccountException
    {
        // Before anything is read or removed, so a refusal has written nothing but its event.
        // An abandoned enrolment has no live factor to ask a code from, so for it the password
        // alone is asked.
        $refusal = ($this->confirmIdentity)($userId, $password, $code, ReauthenticationPurpose::DisableMfa);

        if ($refusal instanceof AccountException) {
            return $refusal;
        }

        $user = $this->users->lockById($userId);

        if (!$user instanceof User) {
            throw AccountException::invalidToken();
        }

        // Nothing to disable if neither a live nor a provisional secret exists. A provisional
        // secret alone can be cancelled here, which clears an abandoned enrollment.
        if (!$user->hasEnrolledTotp() && null === $user->totpSecretEncryptedProvisional()) {
            throw AccountException::noEnrolledTotp();
        }

        $user->clearTotpSecret();
        $this->recoveryCodes->deleteAllForUser($user->id());
        $this->em->flush();

        ($this->revokeAllSessions)($user->id(), endAccessTokens: false);

        $this->audit->record(SecurityEventType::MfaDisabled, $user->id());

        return null;
    }
}
