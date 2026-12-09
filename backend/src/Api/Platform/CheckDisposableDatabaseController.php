<?php

declare(strict_types=1);

namespace App\Api\Platform;

use App\Api\Platform\Response\CheckDisposableDatabaseResponse;
use App\Platform\Application\Service\CheckDisposableDatabaseService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * GET /health/disposable — may the data in this database be destroyed?
 *
 * The question a test suite, a fixture load or a reset has to ask before it writes anything.
 * It is answered by the database rather than by the environment, for the reason in
 * {@see \App\Platform\Application\DisposableDatabaseMarker}.
 *
 * Unauthenticated, like the other two health routes: the caller is a test runner or a script
 * that has no credentials, and a guard nobody can reach is a guard nobody uses. It discloses
 * one boolean, and the interesting value — "yes, wipe me" — is only ever true where there is
 * nothing to protect.
 *
 * **404 when unmarked, not 200 with false.** A caller that only looks at the status code then
 * still refuses, and so does one talking to a deployment too old to have this route at all.
 * Every uncertain answer has to land on "do not touch this database".
 */
#[Route('/health/disposable', name: 'health_disposable', methods: ['GET'])]
#[IsGranted('PUBLIC_ACCESS')]
final readonly class CheckDisposableDatabaseController
{
    public function __construct(
        private CheckDisposableDatabaseService $checkDisposableDatabase,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        $result = ($this->checkDisposableDatabase)();

        return new JsonResponse(
            CheckDisposableDatabaseResponse::from($result),
            $result['disposable'] ? JsonResponse::HTTP_OK : JsonResponse::HTTP_NOT_FOUND,
        );
    }
}
