<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\PasswordHasher;
use App\Account\Application\Totp;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\ReauthenticationPurpose;
use App\Shared\Domain\SecretDecryptionFailed;
use App\Shared\Domain\SecretEncryptor;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use NoDiscard;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Re-checks the signed-in user's current credentials before a change that cannot be undone.
 *
 * A session proves that someone once signed in, not that the person holding it is the owner: a
 * cookie lifted from an unlocked browser is a session. The changes that would let that person
 * keep the account for good, or destroy it, ask again (ADR-0052): the current password and, when
 * a second factor is enrolled, a code from it.
 *
 * The code is spent like any other: its time step is recorded, so the code that signed the owner
 * in a few seconds ago cannot also confirm this, and a code seen over a shoulder works once. Every
 * failure is the same refusal (see {@see AccountException::reauthenticationFailed()}).
 *
 * A refusal is RETURNED, not thrown, and it is recorded as a security event naming the account,
 * what it was for and which of the two was wrong (never the value). Thrown from inside the
 * caller's transaction it would roll the event back with everything else, which is how a wrong
 * password before "delete my account" went unrecorded (ADR-0052, ADR-0054). The caller returns
 * it out of its own transaction and throws it after the commit, as the other refusals that
 * must leave a trace do (ADR-0049); nothing has been written before the check, so committing
 * a refused one loses nothing.
 *
 * This is the check, not the throttle. What limits guessing is the `#[RateLimit]` on each endpoint
 * that calls it, which charges every request, the failed ones included.
 */
final readonly class ConfirmIdentityService
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher,
        private Totp $totp,
        private SecretEncryptor $encryptor,
        private AuditFacade $audit,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @return AccountException|null the refusal to throw once the caller's transaction is over, or null when confirmed
     */
    #[NoDiscard('A refusal is returned so that its event is committed: return it out of your transaction and throw it after.')]
    public function __invoke(Uuid $userId, string $password, ?string $code, ReauthenticationPurpose $purpose): ?AccountException
    {
        // The row is locked, so a code that is replayed in parallel is spent once, and a factor
        // that is reset meanwhile is seen as reset.
        return Atomically::run($this->em, function () use ($userId, $password, $code, $purpose): ?AccountException {
            $user = $this->users->lockById($userId);

            // No account to name, so nothing to record; a signed-in caller does not get here.
            if (!$user instanceof User) {
                return AccountException::reauthenticationFailed();
            }

            if (!$this->hasher->verify($user->passwordHash(), $password)) {
                return $this->refuse($user, $purpose, 'password');
            }

            if ($user->hasEnrolledTotp() && !$this->acceptsCode($user, $code)) {
                return $this->refuse($user, $purpose, 'code');
            }

            return null;
        });
    }

    private function refuse(User $user, ReauthenticationPurpose $purpose, string $failed): AccountException
    {
        // What was asked for and which proof was wrong. Never the value, the hash or the length.
        $this->audit->record(SecurityEventType::ReauthenticationFailed, $user->id(), [
            'purpose' => $purpose->value,
            'failed' => $failed,
        ]);

        return AccountException::reauthenticationFailed();
    }

    private function acceptsCode(User $user, ?string $code): bool
    {
        $encrypted = $user->totpSecretEncrypted();

        if (null === $code || '' === $code || null === $encrypted || '' === $encrypted) {
            return false;
        }

        try {
            $secret = $this->encryptor->decrypt($encrypted);
        } catch (SecretDecryptionFailed) {
            return false;
        }

        $step = $this->totp->verify($secret, $code);

        return null !== $step && $this->users->advanceTotpTimestep($user->id(), $step);
    }
}
