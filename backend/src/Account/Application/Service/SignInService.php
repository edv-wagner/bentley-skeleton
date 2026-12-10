<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\IssuedSession;
use App\Account\Application\TwoFactorChallenge;
use App\Account\Domain\AccountException;
use App\Account\Domain\SignInSource;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @responsibility Turns valid credentials into an authenticated session or an MFA challenge.
 *
 * Verifying the password takes the better part of a second, and an administrator can reset it in
 * that time. The account row is therefore locked before anything is issued, and the credential
 * that was verified is compared with the one now stored: a sign-in that verified a password which
 * has since been replaced is refused like a wrong password, not finished (ADR-0049).
 */
final readonly class SignInService
{
    public function __construct(
        private AuthenticateUserService $authenticate,
        private CompleteSessionService $completeSession,
        private AuditFacade $audit,
        private IssueTwoFactorChallengeService $issueChallenge,
        private UserRepository $users,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(string $username, string $password, ?string $ipAddress, ?string $userAgent): IssuedSession|TwoFactorChallenge
    {
        $user = ($this->authenticate)($username, $password, SignInSource::fromAddress($ipAddress));
        $verifiedHash = $user->passwordHash();

        return Atomically::run($this->em, function () use ($user, $verifiedHash, $ipAddress, $userAgent): IssuedSession|TwoFactorChallenge {
            // Locking refreshes the entity, so what is compared is what is stored now.
            $locked = $this->users->lockById($user->id());

            if (!$locked instanceof User || $locked->passwordHash() !== $verifiedHash) {
                throw AccountException::invalidCredentials();
            }

            return $this->issue($locked, $ipAddress, $userAgent);
        });
    }

    private function issue(User $user, ?string $ipAddress, ?string $userAgent): IssuedSession|TwoFactorChallenge
    {
        // MFA branches AFTER the password check, so the anti-enumeration responses of
        // AuthenticateUserService stay byte-identical for wrong-password vs. unknown-user.
        // The password being correct is what makes revealing "MFA applies" safe here.
        if ($user->mfaApplies()) {
            if (null === $user->totpSecretEncrypted()) {
                // Required by an admin but never enrolled. The user cannot enroll at the
                // login prompt (that would be a phishing primitive), so this is a dead end
                // they hand to an administrator rather than a step they complete.
                throw AccountException::mfaRequiredNotEnrolled();
            }

            return ($this->issueChallenge)($user);
        }

        $session = ($this->completeSession)($user, [], $ipAddress, $userAgent);

        $this->audit->record(SecurityEventType::LoginSucceeded, $user->id());

        return $session;
    }
}
