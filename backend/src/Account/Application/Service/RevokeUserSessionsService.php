<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Ends every session belonging to one user at an administrator's request.
 *
 * The answer to "their laptop was stolen" that does not also lock them out of their account.
 * Suspension does this too, but as a side effect of something much heavier.
 *
 * The audit row is written by {@see RevokeAllSessionsService}, with the administrator as actor
 * and the account as subject; a second row here would say the same thing twice.
 */
final readonly class RevokeUserSessionsService
{
    public function __construct(
        private LoadAdministeredUserService $loadUser,
        private RevokeAllSessionsService $revokeAll,
    ) {
    }

    public function __invoke(Uuid $userId, Uuid $revokedBy): int
    {
        ($this->loadUser)($userId, $revokedBy, 'user.update');

        return ($this->revokeAll)($userId, $revokedBy);
    }
}
