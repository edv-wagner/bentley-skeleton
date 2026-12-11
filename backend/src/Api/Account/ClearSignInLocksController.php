<?php

declare(strict_types=1);

namespace App\Api\Account;

use App\Account\Application\Service\ClearSignInLocksService;
use App\Api\Attribute\RateLimit;
use App\Api\Security\AuthenticatedUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * DELETE /api/v1/admin/users/{id}/sign-in-locks.
 *
 * Lifts the account-wide lock and every per-source lock of one account: the action for an owner
 * who is refused at the sign-in screen (ADR-0054). Reactivating a suspended account is another
 * thing and leaves the locks alone.
 */
#[Route(
    '/api/v1/admin/users/{id}/sign-in-locks',
    name: 'delete_clear_sign_in_locks',
    requirements: ['id' => Requirement::UUID],
    methods: ['DELETE'],
)]
#[IsGranted('user.update')]
#[RateLimit(policy: 'admin_write', keyedBy: 'user')]
final readonly class ClearSignInLocksController
{
    public function __construct(private ClearSignInLocksService $clearSignInLocks)
    {
    }

    public function __invoke(string $id, #[CurrentUser] AuthenticatedUser $actor): JsonResponse
    {
        ($this->clearSignInLocks)(Uuid::fromString($id), $actor->id());

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
