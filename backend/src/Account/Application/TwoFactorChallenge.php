<?php

declare(strict_types=1);

namespace App\Account\Application;

/**
 * A half-authenticated session: the password checked out, the second factor has not.
 *
 * Carries the challenge access token and a CSRF value, and no refresh token: a refresh cookie
 * issued before the second factor is verified would bypass MFA for its whole 30-day lifetime
 * (ADR-0026). The challenge token reuses the access-cookie slot and expires in ~120 s, so an
 * abandoned challenge clears itself. The CSRF value is not a credential; it only lets the verify
 * endpoints tell the page's own request from a forged one, since the access cookie that
 * authenticates them is sent by the browser to any request (ADR-0053).
 */
final readonly class TwoFactorChallenge
{
    public function __construct(
        public string $userId,
        public string $username,
        public string $accessToken,
        public int $accessTtlSeconds,
        public string $csrfToken,
    ) {
    }
}
