<?php

declare(strict_types=1);

namespace App\Api\Listener;

use App\Api\Security\AuthCookies;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Double-submit CSRF protection for the cookie-authenticated endpoints.
 *
 * Cookie authentication means the browser attaches credentials to cross-site requests
 * automatically — that is the whole CSRF problem. The defence: a value that exists both in a
 * JavaScript-readable cookie and in a request header. Another origin can *cause* our cookies
 * to be sent, but the same-origin policy stops it *reading* them, so it cannot set the header.
 *
 * SameSite=Strict already blocks the classic attack; this is the second lock. SameSite has
 * had bypasses, is relaxed by some browsers for top-level navigations, and is a single
 * attribute one careless change can weaken.
 *
 * Applied to every unsafe request under /api/v1/. It used to be an allowlist of the three
 * auth paths that act on the refresh cookie, on the reasoning that everything else needs an
 * access token a cross-site request cannot mint. But the access token is itself a cookie the
 * browser attaches automatically, so that reasoning only ever held for endpoints that did not
 * exist yet: an administrative write is exactly the request an attacker wants to forge, and
 * the ACL does not help, because the victim genuinely holds the permission.
 *
 * A prefix rather than a longer list, because an exact-match list cannot express a route with
 * a parameter in it (/api/v1/admin/users/{id}) — and a list that silently fails to cover new
 * endpoints is worse than no list, since nothing reports the gap.
 *
 * Safe methods are exempt, as is a request that presents no credential and no CSRF cookie: see
 * tokensMatch() for why a missing cookie is only excused when nothing is being protected.
 */
#[AsEventListener(event: RequestEvent::class, priority: 8)]
final readonly class CsrfDoubleSubmitSubscriber
{
    /** Everything under here acts on cookie-borne credentials, so it needs a second proof. */
    private const string PROTECTED_PREFIX = '/api/v1/';

    /**
     * The two requests that must work for someone whose CSRF cookie is gone while a stale
     * credential cookie is not: signing in replaces every cookie, and signing out clears them.
     * Refusing either would strand the client with cookies it cannot get rid of, because the
     * credential cookies are HttpOnly. A mismatching token is still refused here; only the
     * absence of the cookie is excused, and neither endpoint acts on an existing session.
     */
    private const array RECOVERY_PATHS = ['/api/v1/auth/login', '/api/v1/auth/logout'];

    public function __construct(private AuthCookies $cookies, private bool $enabled = true)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->isProtected($request)) {
            return;
        }

        if (!$this->tokensMatch($request)) {
            $event->setResponse($this->refuse($request->getPathInfo()));
        }
    }

    private function tokensMatch(Request $request): bool
    {
        $cookie = $request->cookies->get($this->cookies->csrfName());

        if (!\is_string($cookie) || '' === $cookie) {
            // No CSRF cookie is excused only when there is nothing to protect: no session was
            // ever established, and the endpoint says so far more informatively. A browser
            // that holds an access or refresh cookie is sending a credential automatically, so
            // a missing token is exactly what a forged request looks like. That covers the MFA
            // window (the challenge rides in an access cookie), and a refresh cookie planted by
            // a sibling subdomain, which would otherwise start a session in the attacker's
            // account (ADR-0053).
            return !$this->carriesACredential($request)
                || \in_array($request->getPathInfo(), self::RECOVERY_PATHS, true);
        }

        $header = $request->headers->get(AuthCookies::CSRF_HEADER);

        return \is_string($header) && hash_equals($cookie, $header);
    }

    private function carriesACredential(Request $request): bool
    {
        foreach ([$this->cookies->accessName(), $this->cookies->refreshName()] as $name) {
            $value = $request->cookies->get($name);

            if (\is_string($value) && '' !== $value) {
                return true;
            }
        }

        return false;
    }

    private function isProtected(Request $request): bool
    {
        // Safe methods do not act, so they need no CSRF token — and requiring one on GET
        // breaks ordinary navigation for no benefit.
        if ($request->isMethodSafe()) {
            return false;
        }

        return str_starts_with($request->getPathInfo(), self::PROTECTED_PREFIX);
    }

    private function refuse(string $instance): JsonResponse
    {
        $response = new JsonResponse([
            'type' => 'https://datatracker.ietf.org/doc/html/rfc9457',
            'title' => 'Forbidden',
            'status' => Response::HTTP_FORBIDDEN,
            'detail' => \sprintf(
                'This request is missing or has an incorrect %s header. Send the value of the '
                .'%s cookie in that header.',
                AuthCookies::CSRF_HEADER,
                $this->cookies->csrfName(),
            ),
            'instance' => $instance,
        ], Response::HTTP_FORBIDDEN);

        $response->headers->set('Content-Type', 'application/problem+json');

        return $response;
    }
}
