<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\IssuedSession;
use App\Account\Application\RecoveryCodeHasher;
use App\Account\Domain\AccountException;
use App\Account\Domain\MfaRecoveryCodeRepository;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Burns one recovery code in lieu of the TOTP second factor.
 *
 * The code is spent with one conditional UPDATE and the session is opened only when that
 * UPDATE spent it, so a code presented by several requests at once opens exactly one session
 * (ADR-0049). The account row is locked first and held until the session exists, so a factor
 * reset or re-enrolment, which deletes the codes and ends the sessions, happens entirely before
 * this request or entirely after it: a session cannot be opened behind the revocation.
 */
final readonly class UseTwoFactorRecoveryService
{
    public function __construct(
        private UserRepository $users,
        private MfaRecoveryCodeRepository $recoveryCodes,
        private RecoveryCodeHasher $hasher,
        private CompleteSessionService $completeSession,
        private AuditFacade $audit,
        private Clock $clock,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(Uuid $userId, string $code, ?string $ipAddress, ?string $userAgent): IssuedSession
    {
        return Atomically::run($this->em, function () use ($userId, $code, $ipAddress, $userAgent): IssuedSession {
            $user = $this->users->lockById($userId);

            if (!$user instanceof User) {
                throw AccountException::invalidRecoveryCode();
            }

            // Strip everything that is not a digit, so a caller who copies "123-456-7890" is not
            // punished for the formatting the enrollment screen chose. The hash is taken of the
            // normalized form, so lookup is format-independent.
            $normalized = preg_replace('/\D/', '', $code) ?? '';

            // One response for "no such code", "already used", and "belongs to another user":
            // revealing which would turn the recovery endpoint into a guessing oracle.
            if ('' === $normalized || !$this->recoveryCodes->spend($user->id(), $this->hasher->keyed($normalized), $this->hasher->legacy($normalized), $this->clock->now())) {
                throw AccountException::invalidRecoveryCode();
            }

            // High severity: a recovery code is the fallback for a lost device, so spending one
            // means the caller could not authenticate normally — exactly what a review pages on.
            $this->audit->record(SecurityEventType::MfaRecoveryUsed, $user->id());

            // A recovery code proves factor ownership, so the session is minted with the same
            // `amr: ['totp']` a successful TOTP verify would carry.
            return ($this->completeSession)($user, ['totp'], $ipAddress, $userAgent);
        });
    }
}
