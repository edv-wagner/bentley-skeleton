<?php

declare(strict_types=1);

namespace App\Account\Application;

use App\Account\Application\Service\ConfirmIdentityService;
use App\Account\Application\Service\PurgeExpiredLoginFailuresService;
use App\Account\Application\Service\RevokeAllSessionsService;
use App\Account\Domain\RefreshTokenRepository;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Shared\Domain\DomainProblem;
use App\Shared\Domain\ReauthenticationPurpose;
use DateTimeImmutable;
use NoDiscard;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Exposes the Account context to other contexts as a single narrow surface.
 *
 * Mostly read-only. The two writes below exist because GDPR erasure and data retention are
 * Audit's responsibility but act on Account's data — and the alternative is Audit reaching
 * into Account's repositories, which is the coupling INV-02 exists to prevent. Account decides
 * what "revoke every session" means; Audit only says when.
 */
final readonly class AccountFacade
{
    public function __construct(
        private UserRepository $users,
        private RefreshTokenRepository $refreshTokens,
        private RevokeAllSessionsService $revokeAllSessions,
        private ConfirmIdentityService $confirmIdentity,
        private PurgeExpiredLoginFailuresService $purgeLoginFailures,
    ) {
    }

    public function findById(Uuid $userId): ?User
    {
        return $this->users->findById($userId);
    }

    public function usernameOf(Uuid $userId): ?string
    {
        return $this->users->findById($userId)?->username();
    }

    /**
     * May this account sign in right now, by status alone?
     *
     * False for an unknown id. Lets Acl count only the administrators who can actually act when
     * it asks whether a change would leave one behind.
     */
    public function canSignIn(Uuid $userId): bool
    {
        return $this->users->findById($userId)?->status()->canAuthenticate() ?? false;
    }

    /**
     * Does an access token issued at `$issuedAt` (Unix seconds) still belong to a live session?
     *
     * The one server-side question the otherwise stateless authenticator asks per request
     * (ADR-0048): false for an account that cannot sign in, for an unknown id, and for a token
     * issued before the account's revocation marker. The user row is the one the permission
     * check loads anyway, so Doctrine's identity map makes this free on a request that
     * authorizes at all.
     */
    public function acceptsAccessToken(Uuid $userId, int $issuedAt): bool
    {
        return $this->users->findById($userId)?->acceptsTokenIssuedAt($issuedAt) ?? false;
    }

    /**
     * Ask the signed-in user to prove who they are again, before something that cannot be undone.
     *
     * Their current password and, when a second factor is enrolled, a fresh code from it. Called
     * by GDPR self-erasure, which is Audit's to carry out and Account's to authenticate.
     *
     * A refusal is returned and not thrown, because it is recorded and the record has to survive
     * the caller's transaction: return it out of that transaction and throw it after (ADR-0054).
     *
     * @return DomainProblem|null why the password or the code is not accepted, or null when both are
     */
    #[NoDiscard('A refusal is returned so that its event is committed: return it out of your transaction and throw it after.')]
    public function confirmIdentity(Uuid $userId, string $password, ?string $code, ReauthenticationPurpose $purpose): ?DomainProblem
    {
        return ($this->confirmIdentity)($userId, $password, $code, $purpose);
    }

    public function exists(Uuid $userId): bool
    {
        return null !== $this->users->findById($userId);
    }

    /**
     * End every session belonging to a user.
     *
     * Called by GDPR erasure: an anonymised account whose tokens still work is not erased.
     *
     * @param Uuid|null $actorId the administrator acting on the account, when it is not the owner
     *
     * @return int how many tokens were revoked
     */
    public function revokeAllSessions(Uuid $userId, ?Uuid $actorId = null): int
    {
        return ($this->revokeAllSessions)($userId, $actorId);
    }

    /**
     * Delete tokens whose retention period has ended.
     *
     * Expired tokens carry an IP address and a user agent, so removing them is a
     * data-minimisation obligation rather than housekeeping — which is why the Audit context
     * schedules it, and why the deletion itself happens here.
     *
     * @return array{refreshTokens: int}
     */
    public function purgeExpiredTokens(DateTimeImmutable $before): array
    {
        return [
            'refreshTokens' => $this->refreshTokens->deleteExpired($before),
        ];
    }

    /**
     * Delete the per-source failed sign-in counts that have gone quiet for the retention period.
     *
     * The same data-minimisation job as the tokens above (a row is a digest of an address next to
     * an account), run by the same schedule (ADR-0054).
     *
     * @return int how many counts were removed
     */
    public function purgeExpiredLoginFailures(): int
    {
        return ($this->purgeLoginFailures)();
    }
}
