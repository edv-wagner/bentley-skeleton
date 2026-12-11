<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Acl\Application\AclFacade;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Loads the account an administrator acts on, refusing when the administrator may not act on it.
 *
 * Every administrative write on a single account starts here, so the two checks the endpoint's
 * `#[IsGranted]` cannot make are made once (ADR-0047):
 *
 *  1. Object level. `#[IsGranted('user.update')]` carries no subject, so it answers "does a
 *     role carry this permission?" and never consults entries on this one account. The list
 *     endpoint filters by those entries; a single-account endpoint that did not would
 *     disagree with it (INV-19). A refusal is "no such account", exactly as the list shows it,
 *     so the answer does not confirm that a hidden account exists.
 *  2. The ceiling. The actor must hold everything the target holds, and only a super
 *     administrator may act on one. Otherwise `user.update` is a way to take over an
 *     administrator: reset their password, strip their second factor, sign in as them.
 */
final readonly class LoadAdministeredUserService
{
    public function __construct(
        private UserRepository $users,
        private AclFacade $acl,
    ) {
    }

    /**
     * @param string $permission the permission the endpoint demands, e.g. `user.update`
     */
    public function __invoke(Uuid $userId, Uuid $actorId, string $permission): User
    {
        $user = $this->users->findById($userId);

        if (!$user instanceof User || !$this->acl->isGranted($actorId, $permission, $user)) {
            throw AccountException::noSuchAccount();
        }

        $this->acl->refuseActingOn($actorId, $userId);

        return $user;
    }
}
