<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\RefreshToken;
use App\Account\Domain\RefreshTokenRepository;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Audit\Application\AuditFacade;
use App\Shared\Application\Atomically;
use App\Shared\Domain\Clock;
use App\Shared\Domain\SecretGenerator;
use App\Shared\Domain\SecurityEventType;
use App\Shared\Domain\TokenHash;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @responsibility Exchanges a refresh token for its successor, detecting reuse.
 *
 * The token is consumed with one conditional UPDATE, so of any number of requests presenting it
 * at once exactly one gets a successor and the rest are reuse (ADR-0049). The account row is
 * locked first, so a rotation and the "sign out everywhere" that races it happen one after the
 * other: whichever is second sees what the first committed, and a successor cannot be inserted
 * behind a revocation that has already swept the family.
 */
final readonly class RotateRefreshTokenService
{
    public function __construct(
        private RefreshTokenRepository $tokens,
        private UserRepository $users,
        private SecretGenerator $secrets,
        private AuditFacade $audit,
        private Clock $clock,
        private EntityManagerInterface $em,
        private int $ttlSeconds = 2_592_000,
    ) {
    }

    /**
     * @param string $presentedCsrf the CSRF token that came with the refresh cookie; the family must have issued it (ADR-0054)
     *
     * @return array{token: RefreshToken, plaintext: string, csrfToken: string} the successor, its plaintext, and the CSRF token it is bound to
     *
     * @throws AccountException on an unknown, expired, revoked or already-used token, one presented
     *                          with a CSRF token its family did not issue, one from a session that
     *                          began before the account's sessions were last ended, or one of an
     *                          account that may not sign in
     */
    public function __invoke(string $presentedPlaintext, string $presentedCsrf, ?string $ipAddress, ?string $userAgent): array
    {
        $presented = $this->tokens->findByHash(TokenHash::of($presentedPlaintext)->value);

        if (null === $presented) {
            throw AccountException::invalidToken();
        }

        // A refusal is returned out of the transaction and thrown here. Thrown inside, it would
        // roll back what the refusal consists of: the revoked family and the reuse event.
        $outcome = Atomically::run($this->em, fn (): array|AccountException => $this->rotate($presented, $presentedCsrf, $ipAddress, $userAgent));

        if ($outcome instanceof AccountException) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * @return array{token: RefreshToken, plaintext: string, csrfToken: string}|AccountException
     */
    private function rotate(RefreshToken $presented, string $presentedCsrf, ?string $ipAddress, ?string $userAgent): array|AccountException
    {
        $now = $this->clock->now();

        // First, before anything is decided from state that another request may be changing.
        $user = $this->users->lockById($presented->user()->id());

        if (!$user instanceof User) {
            return AccountException::invalidToken();
        }

        $refusal = $this->refusalFor($presented, $presentedCsrf, $user, $now, $ipAddress);

        if ($refusal instanceof AccountException) {
            return $refusal;
        }

        $plaintext = $this->secrets->generate();
        // A new one with every token, so the pair a client holds changes whenever its refresh
        // token does, and a CSRF token seen once is of no use after the next rotation.
        $csrfToken = $this->secrets->generate(16);

        $successor = new RefreshToken(
            tokenHash: TokenHash::of($plaintext)->value,
            user: $user,
            createdAt: $now,
            expiresAt: $now->modify(\sprintf('+%d seconds', $this->ttlSeconds)),
            // Same family: rotation extends the chain rather than starting a new one, which
            // is what lets a reuse anywhere in it revoke the whole thing.
            familyId: $presented->familyId(),
            parentId: $presented->id(),
            ipAddress: $ipAddress,
            userAgent: $userAgent,
            // The family's authentication method travels with it, so a refresh reissues an
            // access token carrying the same amr claim (ADR-0026).
            amr: $presented->amr(),
            csrfHash: TokenHash::of($csrfToken)->value,
        );

        // The decision. Everything above was read; this is the one write that says who got the
        // token. Zero rows means another request used or revoked it after it was read here.
        if (!$this->tokens->consume($presented->id(), $successor->id(), $now)) {
            $this->em->refresh($presented);

            return $presented->isUsed()
                ? $this->refuseReuse($presented, $now, $ipAddress)
                : AccountException::invalidToken();
        }

        // The row is already written; this brings the copy in memory in line with it.
        $presented->markUsed($now, $successor->id());
        $this->tokens->save($successor);
        $this->em->flush();

        $this->audit->record(SecurityEventType::RefreshTokenRotated, $user->id(), [
            'familyId' => $presented->familyId()->toRfc4122(),
        ]);

        return ['token' => $successor, 'plaintext' => $plaintext, 'csrfToken' => $csrfToken];
    }

    /**
     * Why this token may not be rotated, or null when it may. The account is already locked.
     */
    private function refusalFor(RefreshToken $presented, string $presentedCsrf, User $user, DateTimeImmutable $now, ?string $ipAddress): ?AccountException
    {
        // The security-critical branch. A token that has ALREADY been rotated is being
        // presented a second time, which means one of:
        //
        //   - it was stolen, used by the attacker, and the legitimate client has just caught
        //     up (or the reverse); or
        //   - the client refreshed twice concurrently — which is why the SPA does
        //     single-flight refresh.
        //
        // We cannot distinguish the two, so we assume the worse one and revoke the entire
        // family. Both parties are logged out, which is recoverable; leaving a live stolen
        // token in circulation is not. "Used" only ever turns true, so a copy read before the
        // lock that says so is as good as a fresh one.
        if ($presented->isUsed()) {
            return $this->refuseReuse($presented, $now, $ipAddress);
        }

        if (!$presented->isUsableAt($now)) {
            return AccountException::invalidToken();
        }

        // The token is live, so the question is whether the CSRF token that came with it is the
        // one this family issued. Double-submit only proves cookie equals header, and whoever
        // can plant cookies makes any pair equal (ADR-0054). A refusal and not reuse: the
        // holder of the real pair has done nothing wrong, so nothing is consumed or revoked,
        // and the real client's next refresh still works.
        if (!$presented->acceptsCsrfHash(TokenHash::of($presentedCsrf)->value)) {
            return AccountException::invalidToken();
        }

        // A family that began before the owner ended their sessions is one they ended, however
        // the token came to outlive the bulk revocation: a rotation or a login that was already
        // in flight inserts its row after the UPDATE has run. Refuse it, and take the rest of
        // the family with it (ADR-0048). The account was re-read under the lock, so the marker
        // is the committed one.
        $startedAt = $this->tokens->startedAtOfFamily($presented->familyId()) ?? $presented->createdAt();

        if (!$user->acceptsSessionStartedAt($startedAt)) {
            $this->tokens->revokeFamily($presented->familyId(), $now);
            $this->em->flush();

            return AccountException::invalidToken();
        }

        // Before the token is consumed, not after: a suspended account must not be able to refresh
        // its way to a fresh access token (the check on login would otherwise be bypassable for
        // 30 days), and a refusal that has already minted a successor has left a credential
        // behind that reinstating the account would wake up. The account was re-read under the
        // lock, so the status is the committed one (ADR-0050).
        if (!$user->status()->canAuthenticate()) {
            return AccountException::accountNotActive();
        }

        return null;
    }

    private function refuseReuse(RefreshToken $presented, DateTimeImmutable $now, ?string $ipAddress): AccountException
    {
        $revoked = $this->tokens->revokeFamily($presented->familyId(), $now);
        $this->em->flush();

        $this->audit->record(SecurityEventType::RefreshTokenReuse, $presented->user()->id(), [
            'familyId' => $presented->familyId()->toRfc4122(),
            'tokensRevoked' => $revoked,
            'ipAddress' => $ipAddress,
        ]);

        return AccountException::invalidToken();
    }
}
