<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\IssuedSession;
use App\Account\Application\PasswordHasher;
use App\Account\Domain\AccountException;
use App\Account\Domain\RefreshTokenRepository;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Changes the signed-in user's password after verifying the current one.
 *
 * The caller is already authenticated, so the current password is re-checked here purely to
 * keep a stolen session cookie from becoming a way to take over the account: a browser left
 * unlocked cannot silently rotate the password.
 *
 * Changing the password is the obvious recovery step after a theft, so it ends every session
 * the old password could have opened, access tokens included (ADR-0048). The caller is using
 * one of them, so they get a fresh session in return, with the same authentication methods
 * (`amr`) they came in with: they are not asked to prove a second factor again for an act that
 * already required their current password. This replaces the "other sessions are not touched"
 * rule of ADR-0024.
 *
 * The revocation marker is this second, not the next one: the session issued here is minted in
 * the same second and must be accepted. The cost is that another session's access token minted
 * in this very second survives until it expires; its refresh token does not.
 *
 * The account row is locked throughout, so a sign-in that verified the old password cannot open
 * a session between the change and the revocation (ADR-0049).
 */
final readonly class ChangePasswordService
{
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher,
        private AssertPasswordAcceptableService $assertAcceptable,
        private RefreshTokenRepository $refreshTokens,
        private CompleteSessionService $completeSession,
        private AuditFacade $audit,
        private Clock $clock,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param list<string> $amr how the caller's current session authenticated, carried to the new one
     */
    public function __invoke(
        Uuid $userId,
        string $currentPassword,
        string $newPassword,
        array $amr,
        ?string $ipAddress,
        ?string $userAgent,
    ): IssuedSession {
        return Atomically::run($this->em, function () use ($userId, $currentPassword, $newPassword, $amr, $ipAddress, $userAgent): IssuedSession {
            $user = $this->users->lockById($userId);

            if (!$user instanceof User) {
                // A valid session whose user has since been erased: there is nothing to change.
                throw AccountException::invalidToken();
            }

            if (!$this->hasher->verify($user->passwordHash(), $currentPassword)) {
                throw AccountException::invalidCredentials();
            }

            ($this->assertAcceptable)($newPassword, $user->username());

            $now = $this->clock->now();

            $user->changePassword($this->hasher->hash($newPassword), $now);
            $user->refuseTokensIssuedBefore($now);
            $revoked = $this->refreshTokens->revokeAllForUser($user->id(), $now);
            $this->em->flush();

            $session = ($this->completeSession)($user, $amr, $ipAddress, $userAgent);

            $this->audit->record(SecurityEventType::PasswordChanged, $user->id(), ['sessionsRevoked' => $revoked]);

            return $session;
        });
    }
}
