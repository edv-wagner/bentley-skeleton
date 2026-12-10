<?php

declare(strict_types=1);

namespace App\Api\Security;

use App\Account\Application\AccessTokenIssuer;
use App\Account\Application\AccountFacade;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Authenticates a request from the access-token cookie.
 *
 * The JWT signature proves who minted the token; everything the security layer needs comes from
 * the claims, and permissions above all are resolved separately (ADR-0011). The one thing read
 * from the database is whether the account may still act and whether the token predates a
 * revocation (ADR-0048) — the row the permission check loads anyway.
 *
 * A Bearer header is accepted too, behind a flag, for machine clients that cannot hold
 * cookies. It is off by default: with it on, any endpoint reachable by a browser becomes
 * reachable by a cross-origin script that has obtained a token, and the CSRF protection the
 * cookie scheme provides no longer applies.
 */
final class CookieTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(
        private readonly AccessTokenIssuer $tokens,
        private readonly AuthCookies $cookies,
        private readonly AccountFacade $accounts,
        private readonly bool $allowBearerHeader = false,
    ) {
    }

    public function supports(Request $request): bool
    {
        return null !== $this->extractToken($request);
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $token = $this->extractToken($request);

        if (null === $token) {
            throw new AuthenticationException('No access token.');
        }

        $claims = $this->tokens->decode($token);

        if (null === $claims) {
            throw new AuthenticationException('The access token is invalid or has expired.');
        }

        $userId = Uuid::fromString($claims['sub']);

        // The one server-side check on the authentication path (ADR-0048, amending ADR-0002):
        // the signature proves who minted the token, not that what it was minted for still
        // stands. Suspension, sign-out-everywhere and password or MFA resets move a marker on
        // the account, and a token issued before it is refused here. A pending MFA challenge
        // rides in the same cookie, so it is held to the same rule.
        if (!$this->accounts->acceptsAccessToken($userId, $claims['iat'])) {
            throw new AuthenticationException('The access token was issued before the session was ended.');
        }

        $user = new AuthenticatedUser(
            $userId,
            $claims['username'],
            $claims['roles'],
            $claims['perm_v'],
            $claims['amr'],
            $claims['mfa'],
        );

        // The identifier callback returns the user we already built: there is no user
        // provider round trip, which is the point of a stateless token.
        return new SelfValidatingPassport(
            new UserBadge($user->getUserIdentifier(), static fn (): AuthenticatedUser => $user),
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    /**
     * Also the firewall's entry point: what an unauthenticated request to a protected
     * endpoint receives. A JSON API answers 401 in the same problem+json shape as everything
     * else — there is nowhere to redirect to.
     */
    public function start(Request $request, ?AuthenticationException $authException = null): JsonResponse
    {
        return $this->unauthorized();
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        return $this->unauthorized();
    }

    private function unauthorized(): JsonResponse
    {
        // The exception message is deliberately not echoed: "signature invalid" versus
        // "expired" tells a prober which of the two they achieved.
        return new JsonResponse(
            [
                'type' => 'https://datatracker.ietf.org/doc/html/rfc9457',
                'title' => 'Unauthorized',
                'status' => Response::HTTP_UNAUTHORIZED,
                'detail' => 'Authentication is required to access this resource.',
            ],
            Response::HTTP_UNAUTHORIZED,
            ['Content-Type' => 'application/problem+json'],
        );
    }

    private function extractToken(Request $request): ?string
    {
        $cookie = $request->cookies->get($this->cookies->accessName());

        if (\is_string($cookie) && '' !== $cookie) {
            return $cookie;
        }

        if (!$this->allowBearerHeader) {
            return null;
        }

        $header = $request->headers->get('Authorization');

        if (\is_string($header) && str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }

        return null;
    }
}
