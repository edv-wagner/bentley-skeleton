<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\PasswordHasher;
use App\Account\Application\Totp;
use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Shared\Application\Atomically;
use App\Shared\Domain\SecretDecryptionFailed;
use App\Shared\Domain\SecretEncryptor;
use Doctrine\ORM\EntityManagerInterface;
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
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, string $password, ?string $code): void
    {
        // The row is locked, so a code that is replayed in parallel is spent once, and a factor
        // that is reset meanwhile is seen as reset.
        Atomically::run($this->em, function () use ($userId, $password, $code): void {
            $user = $this->users->lockById($userId);

            if (!$user instanceof User || !$this->hasher->verify($user->passwordHash(), $password)) {
                throw AccountException::reauthenticationFailed();
            }

            if ($user->hasEnrolledTotp() && !$this->acceptsCode($user, $code)) {
                throw AccountException::reauthenticationFailed();
            }
        });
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
