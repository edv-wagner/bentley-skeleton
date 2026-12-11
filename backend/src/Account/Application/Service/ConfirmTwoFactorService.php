<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\Totp;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecretEncryptor;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Activates the provisional TOTP secret on a valid first code.
 *
 * On a correct code the provisional secret becomes live and a fresh set of single-use recovery
 * codes is minted. The plaintext recovery codes are returned once; only their hashes are kept.
 * Every session that authenticated before this factor existed is then revoked — they carry no
 * `amr` and would never be challenged, so they must re-login to pick up the new factor.
 *
 * The confirming code is spent: its time step is recorded like a login's, so the same code
 * cannot then complete one (RFC 6238 section 5.2, ADR-0049).
 */
final readonly class ConfirmTwoFactorService
{
    public function __construct(
        private UserRepository $users,
        private Totp $totp,
        private SecretEncryptor $encryptor,
        private MintRecoveryCodesService $mintRecoveryCodes,
        private RevokeAllSessionsService $revokeAllSessions,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<string> the plaintext recovery codes, shown exactly once
     */
    public function __invoke(Uuid $userId, string $code): array
    {
        // A refusal is returned out of the transaction and thrown here: thrown inside, it would
        // roll back the audit event that records the failed attempt.
        $outcome = Atomically::run($this->em, fn (): array|AccountException => $this->attempt($userId, $code));

        if ($outcome instanceof AccountException) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * @return list<string>|AccountException
     */
    private function attempt(Uuid $userId, string $code): array|AccountException
    {
        // Locked so that a reset or a second enrolment cannot interleave with this one.
        $user = $this->users->lockById($userId);

        if (!$user instanceof User) {
            return AccountException::invalidToken();
        }

        $provisional = $user->totpSecretEncryptedProvisional();

        if (null === $provisional || '' === $provisional) {
            return AccountException::noTotpEnrollmentInProgress();
        }

        $step = $this->totp->verify($this->encryptor->decrypt($provisional), $code);

        // The confirming code is spent like any other: the same code must not then complete a login.
        if (null === $step || !$this->users->advanceTotpTimestep($user->id(), $step)) {
            $this->audit->record(SecurityEventType::MfaChallengeFailed, $user->id());

            return AccountException::invalidTwoFactorCode();
        }

        $user->confirmTotpEnrollment();
        $plaintextCodes = ($this->mintRecoveryCodes)($user);
        $this->em->flush();

        // The current access token still works until it expires, which is how the recovery
        // codes reach the client. The refresh cookie is now dead, so the actor re-authenticates
        // with the new factor on the next login — picking up `amr: ['totp']` for real.
        ($this->revokeAllSessions)($user->id(), endAccessTokens: false);

        $this->audit->record(SecurityEventType::MfaEnrolled, $user->id());

        return $plaintextCodes;
    }
}
