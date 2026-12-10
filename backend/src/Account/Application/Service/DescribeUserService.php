<?php

declare(strict_types=1);

namespace App\Account\Application\Service;

use App\Account\Domain\AccountException;
use App\Account\Domain\LoginFailureRepository;
use App\Account\Domain\SourceLock;
use App\Account\Domain\User;
use App\Account\Domain\UserRepository;
use App\Acl\Application\AclFacade;
use App\Shared\Domain\Clock;
use DateTimeInterface;
use Symfony\Component\Uid\Uuid;

/**
 * @responsibility Assembles the administrative profile of one user account.
 *
 * Includes the effective permission list, which is the question an administrator actually
 * arrives with: not "what roles does this person have?" but "what can they do?". Those differ
 * whenever a group carries a role, which is the normal case.
 *
 * It comes from AclFacade::classLevelPermissionsOf() — the same call /me uses — rather than
 * being assembled here from roles. A second implementation that drifts would show an
 * administrator a list the server disagrees with, and nothing would fail (INV-19).
 */
final readonly class DescribeUserService
{
    private const int MAX_SOURCE_LOCKS = 20;

    public function __construct(
        private UserRepository $users,
        private AclFacade $acl,
        private LoginFailureRepository $failures,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{
     *     id: string, username: string, status: string,
     *     failedLoginCount: int, lockedUntil: string|null, passwordChangedAt: string,
     *     sourceLocks: list<array{source: string, failedCount: int, lockedUntil: string}>,
     *     createdAt: string, aclVersion: int,
     *     roles: list<string>, groups: list<string>, effectivePermissions: list<string>,
     *     mfaEnrolled: bool, mfaRequired: bool
     * }
     */
    public function __invoke(Uuid $userId, Uuid $actorId): array
    {
        $user = $this->users->findById($userId);

        // The same object-level question the list asks (INV-19). A refusal reads as "no such
        // account", so a hidden account is not confirmed to exist.
        if (!$user instanceof User || !$this->acl->isGranted($actorId, 'user.read', $user)) {
            throw AccountException::noSuchAccount();
        }

        return [
            'id' => $user->id()->toRfc4122(),
            'username' => $user->username(),
            'status' => $user->status()->value,
            'failedLoginCount' => $user->failedLoginCount(),
            'lockedUntil' => $user->lockedUntil()?->format(DateTimeInterface::ATOM),
            'sourceLocks' => $this->sourceLocks($userId),
            'passwordChangedAt' => $user->passwordChangedAt()->format(DateTimeInterface::ATOM),
            'createdAt' => $user->createdAt()->format(DateTimeInterface::ATOM),
            // Exposed on purpose: it is what makes "a grant takes effect on the next request"
            // observable rather than a claim (ADR-0011).
            'aclVersion' => $user->aclVersion(),
            'roles' => $this->acl->directRoleNamesOf($userId),
            'groups' => $this->acl->groupNamesOf($userId),
            'effectivePermissions' => $this->acl->classLevelPermissionsOf($userId),
            'mfaEnrolled' => $user->hasEnrolledTotp(),
            'mfaRequired' => $user->isMfaRequired(),
        ];
    }

    /**
     * The sources locked out of this account now: a prefix of each stored digest, the count and
     * the end of the lock, and never the address (ADR-0054). Capped, so an account that is being
     * sprayed from thousands of sources does not turn the detail screen into a list of them.
     *
     * @return list<array{source: string, failedCount: int, lockedUntil: string}>
     */
    private function sourceLocks(Uuid $userId): array
    {
        return array_map(
            static fn (SourceLock $lock): array => [
                'source' => $lock->sourcePrefix,
                'failedCount' => $lock->failedCount,
                'lockedUntil' => $lock->lockedUntil->format(DateTimeInterface::ATOM),
            ],
            $this->failures->activeLocksOf($userId, $this->clock->now(), self::MAX_SOURCE_LOCKS),
        );
    }
}
