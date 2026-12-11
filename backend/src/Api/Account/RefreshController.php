<?php

declare(strict_types=1);

namespace App\Api\Account;

use App\Account\Application\Service\RefreshSessionService;
use App\Api\Attribute\RateLimit;
use App\Api\Security\AuthCookies;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * POST /api/v1/auth/refresh.
 *
 * Public because the access token has, by definition, expired by the time this is called —
 * the refresh cookie is the credential. CSRF double-submit applies, and the CSRF cookie must also be
 * the one this refresh token's family issued (ADR-0054). Reuse detection is what makes a stolen
 * refresh token detectable (ADR-0002).
 */
#[Route('/api/v1/auth/refresh', name: 'auth_refresh', methods: ['POST'])]
#[IsGranted('PUBLIC_ACCESS')]
#[RateLimit('refresh')]
final readonly class RefreshController
{
    public function __construct(
        private RefreshSessionService $refresh,
        private AuthCookies $cookies,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $presented = $request->cookies->get($this->cookies->refreshName());

        $csrf = $request->cookies->get($this->cookies->csrfName());

        $session = ($this->refresh)(
            \is_string($presented) ? $presented : '',
            \is_string($csrf) ? $csrf : '',
            $request->getClientIp(),
            $request->headers->get('User-Agent'),
        );

        $response = new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
        $response->headers->setCookie($this->cookies->access($session->accessToken, $session->accessTtlSeconds));
        $response->headers->setCookie($this->cookies->refresh($session->refreshToken, $session->refreshTtlSeconds));
        $response->headers->setCookie($this->cookies->csrf($session->csrfToken, $session->refreshTtlSeconds));

        return $response;
    }
}
