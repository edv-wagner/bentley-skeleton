<?php

declare(strict_types=1);

namespace App\Api\Account;

use App\Account\Application\Service\ChangePasswordService;
use App\Api\Account\Request\ChangePasswordRequest;
use App\Api\Attribute\RateLimit;
use App\Api\Security\AuthCookies;
use App\Api\Security\AuthenticatedUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * POST /api/v1/auth/change-password.
 *
 * Self-service: the signed-in caller rotates their own password after proving they still know
 * the current one. Every other session ends; the caller's own is re-issued in the response
 * cookies, so they carry on without noticing (ADR-0048).
 */
#[Route('/api/v1/auth/change-password', name: 'post_change_password', methods: ['POST'])]
#[IsGranted('account.update')]
#[RateLimit(policy: 'change_password', keyedBy: 'user')]
final readonly class ChangePasswordController
{
    public function __construct(
        private ChangePasswordService $changePassword,
        private AuthCookies $cookies,
    ) {
    }

    public function __invoke(
        #[CurrentUser]
        AuthenticatedUser $actor,
        #[MapRequestPayload]
        ChangePasswordRequest $payload,
        Request $request,
    ): JsonResponse {
        $session = ($this->changePassword)(
            $actor->id(),
            $payload->currentPassword,
            $payload->newPassword,
            $actor->amr(),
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
