<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\RefreshTokenRepository;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecurityEventType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Ends every session of one user immediately.
 *
 * Revoking the refresh-token families stops the session being renewed; moving the account's
 * `tokens_valid_after` marker stops the access tokens already issued from being accepted, so
 * the end is immediate rather than at the next expiry (ADR-0048).
 *
 * The marker is the start of the NEXT full second, not the current one. A token carries its
 * issue time in whole seconds, so a token minted a few milliseconds before this call shares a
 * second with it, and a marker at "now" would let that token through. Rounding up refuses it,
 * at the price that a token issued in the remainder of this second is refused too: a person
 * signing in again within the same second of being signed out is not a case worth a hole.
 *
 * The account row is locked for the whole of it. Revoking is a bulk UPDATE over the refresh rows
 * that exist when it runs, so a rotation or a login that inserts its row afterwards would
 * otherwise keep a session the owner just ended. Everything that opens or renews a session takes
 * the same lock (ADR-0049), so each is entirely before this or entirely after it, and the ones
 * that come after find the revocation already committed.
 */
final readonly class RevokeAllSessionsService
{
    public function __construct(
        private RefreshTokenRepository $tokens,
        private UserRepository $users,
        private AuditFacade $audit,
        private Clock $clock,
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * @param Uuid|null $actorId         the administrator who ended the sessions, or null when the owner did
     * @param bool      $endAccessTokens false to leave the access tokens already issued running until
     *                                   they expire: the two-factor enrolment flows end the refresh side
     *                                   so the next sign-in picks up the factor, but the caller is still
     *                                   using the access token that delivers their recovery codes
     *
     * @return int how many refresh tokens were revoked
     */
    public function __invoke(Uuid $userId, ?Uuid $actorId = null, bool $endAccessTokens = true): int
    {
        return Atomically::run($this->em, function () use ($userId, $actorId, $endAccessTokens): int {
            $now = $this->clock->now();

            $user = $this->users->lockById($userId);

            if ($endAccessTokens) {
                $user?->refuseTokensIssuedBefore($now->modify('+1 second'));
            }

            $revoked = $this->tokens->revokeAllForUser($userId, $now);
            $this->em->flush();

            // The actor is whoever pressed the button, and the request context the audit trail
            // attaches is theirs: recording the owner as the actor of an administrator's action
            // would file the administrator's address and user agent under the owner, and hand
            // both to them in their own data export.
            $this->audit->record(SecurityEventType::AllSessionsRevoked, $actorId ?? $userId, [
                'subjectId' => $userId->toRfc4122(),
                'tokensRevoked' => $revoked,
            ]);

            return $revoked;
        });
    }
}
