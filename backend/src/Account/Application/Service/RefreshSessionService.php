<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\AccessTokenIssuer;
use App\Account\Application\IssuedSession;
use App\Account\Domain\AccountException;
use App\Acl\Application\AclFacade;

/**
 * @responsibility Exchanges a valid refresh token for a fresh session.
 */
final readonly class RefreshSessionService
{
    public function __construct(
        private RotateRefreshTokenService $rotate,
        private AccessTokenIssuer $accessTokens,
        private AclFacade $acl,
        private int $refreshTtlSeconds = 2_592_000,
    ) {
    }

    /**
     * @param string $presentedCsrf the value of the CSRF cookie; the token's family must have issued it (ADR-0054)
     */
    public function __invoke(string $presentedToken, string $presentedCsrf, ?string $ipAddress, ?string $userAgent): IssuedSession
    {
        if ('' === $presentedToken) {
            throw AccountException::invalidToken();
        }

        $rotated = ($this->rotate)($presentedToken, $presentedCsrf, $ipAddress, $userAgent);
        $user = $rotated['token']->user();

        // An account that may not sign in was refused by the rotation, before it consumed anything.
        // Roles and acl_version are re-read on every refresh, so a permission change reaches
        // the client within one access-token lifetime at the very latest — and immediately
        // for anything resolved server-side (ADR-0011).
        $roles = $this->acl->roleNamesOf($user->id());

        // The second factor, if the family had one, is preserved on refresh — MFA is not
        // re-challenged, because it was already proved when the family started (ADR-0026).
        $amr = $rotated['token']->amr();

        return new IssuedSession(
            userId: $user->id()->toRfc4122(),
            username: $user->username(),
            roles: $roles,
            accessToken: $this->accessTokens->issue($user->id(), $user->username(), $roles, $user->aclVersion(), $amr),
            accessTtlSeconds: $this->accessTokens->ttlSeconds(),
            refreshToken: $rotated['plaintext'],
            refreshTtlSeconds: $this->refreshTtlSeconds,
            csrfToken: $rotated['csrfToken'],
        );
    }
}
