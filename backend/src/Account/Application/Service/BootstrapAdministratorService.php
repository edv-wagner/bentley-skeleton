<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Application\CreatedUser;
use App\Account\Domain\UserRepository;
use App\Acl\Application\AclFacade;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Creates the first administrator account on an installation that has none.
 *
 * There is no self-registration (ADR-0024): accounts are issued by an administrator through
 * the admin API. That leaves a fresh production installation with nobody who can issue the
 * first one — the fixtures that seed `admin` in development are removed from the production
 * image and refuse to run against an unmarked database anyway (ADR-0045).
 *
 * So this exists, reachable only from a console command on the host. It is the one path that
 * grants ROLE_SUPER_ADMIN without a caller who already holds it, and it closes the moment it
 * has been used: once any account holds the role, this refuses.
 */
final readonly class BootstrapAdministratorService
{
    public function __construct(
        private CreateUserService $createUser,
        private UserRepository $users,
        private AclFacade $acl,
    ) {
    }

    /**
     * The created account, or null when the installation already has accounts.
     *
     * Null rather than an exception, because the caller is an installer that runs on every
     * deploy: "this is not a fresh installation" is the expected answer on every run after
     * the first, and an installer should not need to distinguish a refusal from a failure.
     *
     * The question is "are there any accounts at all", not "is there an administrator". It is
     * the stricter of the two and Account can answer it without asking Acl anything — and an
     * installation that has users but no administrator is not a case to fix by quietly
     * minting one: somebody removed a role, and that deserves a human.
     */
    public function __invoke(string $username): ?CreatedUser
    {
        if ($this->users->countAll() > 0) {
            return null;
        }

        // The new account is recorded as its own creator. There is no other honest answer:
        // no administrator existed at this moment, and inventing an actor id would put a
        // reference to nobody into the audit log.
        $created = ($this->createUser)($username, Uuid::v7());

        // Acl decides what "administrator" means; Account only says who becomes one.
        $this->acl->makeAdministrator(
            Uuid::fromString($created->userId),
            Uuid::fromString($created->userId),
        );

        return $created;
    }
}
