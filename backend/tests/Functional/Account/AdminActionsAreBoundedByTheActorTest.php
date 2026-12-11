<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Application\Service\ChangeUserStatusService;
use App\Account\Domain\User;
use App\Account\Domain\UserStatus;
use App\Acl\Domain\AclEffect;
use App\Acl\Domain\AclException;
use App\Acl\Domain\PermissionCatalog;
use App\Audit\Application\Service\EraseUserService;
use App\Shared\Domain\ProblemKind;
use App\Tests\Functional\ApiTestCase;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A delegated administrator may only act on accounts they could be (ADR-0047).
 *
 * `user.update` and `user.delete` are licences to manage accounts, not to take over a
 * super administrator. Each endpoint that acts on one account by id is held to the same four
 * rules: the account must be visible to the caller for that permission (404 otherwise), it must
 * not hold more than the caller does (403), a super administrator may only be touched by one,
 * and the credential-reset routes refuse the caller's own account (409).
 */
final class AdminActionsAreBoundedByTheActorTest extends ApiTestCase
{
    /**
     * @return Generator<string, array{string, string, array<string, mixed>, string}>
     */
    public static function endpoints(): Generator
    {
        foreach (self::succeedingEndpoints() as $name => [$method, $suffix, $body, $permission]) {
            yield $name => [$method, $suffix, $body, $permission];
        }
    }

    /**
     * Every administrative route that acts on one account, with the status a permitted call gets.
     *
     * @return Generator<string, array{string, string, array<string, mixed>, string, int}>
     */
    public static function succeedingEndpoints(): Generator
    {
        yield 'reset password' => ['POST', '/password', [], PermissionCatalog::USER_UPDATE, 200];
        yield 'reset mfa' => ['POST', '/mfa/reset', [], PermissionCatalog::USER_UPDATE, 204];
        yield 'require mfa' => ['PUT', '/mfa/required', ['required' => true], PermissionCatalog::USER_UPDATE, 200];
        yield 'change status' => ['PATCH', '/status', ['status' => 'suspended'], PermissionCatalog::USER_UPDATE, 200];
        yield 'rename' => ['PATCH', '', ['username' => 'renamed.account'], PermissionCatalog::USER_UPDATE, 200];
        yield 'clear sign-in locks' => ['DELETE', '/sign-in-locks', [], PermissionCatalog::USER_UPDATE, 204];
        yield 'revoke sessions' => ['POST', '/sessions/revoke', [], PermissionCatalog::USER_UPDATE, 200];
        yield 'erase' => ['DELETE', '', [], PermissionCatalog::USER_DELETE, 200];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('endpoints')]
    public function testADelegatedAdministratorIsRefusedAgainstASuperAdministrator(string $method, string $suffix, array $body, string $permission): void
    {
        $target = $this->createSuperAdmin('target');
        $this->logIn($this->createDelegate('delegate', $permission));

        $this->json($method, $this->url($target).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        $reloaded = $this->reload($target);
        self::assertSame(UserStatus::Active, $reloaded->status(), 'nothing may have been changed');
        self::assertNotSame('renamed.account', $reloaded->username());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('endpoints')]
    public function testADelegatedAdministratorIsRefusedAgainstAnAccountHoldingMore(string $method, string $suffix, array $body, string $permission): void
    {
        $target = $this->createDelegate('senior', PermissionCatalog::AUDIT_READ);
        $this->logIn($this->createDelegate('junior', $permission));

        $this->json($method, $this->url($target).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertSame(UserStatus::Active, $this->reload($target)->status());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('endpoints')]
    public function testAnObjectLevelDenyOnTheAccountHidesIt(string $method, string $suffix, array $body, string $permission): void
    {
        $target = $this->createUser('protected');
        $caller = $this->createDelegate('denied', $permission);
        $this->grantOnObject($caller, User::class, $target->id(), $permission, AclEffect::Deny);
        $this->logIn($caller);

        $this->json($method, $this->url($target).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame(404, 'a denied account must read as one that does not exist');
        self::assertSame(UserStatus::Active, $this->reload($target)->status());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('endpoints')]
    public function testAClassLevelDenyOnUsersReachesTheSingleAccountEndpoints(string $method, string $suffix, array $body, string $permission): void
    {
        $target = $this->createUser('target');
        $caller = $this->createDelegate('denied', $permission);
        $this->grantOnClass($caller, User::class, $permission, AclEffect::Deny);
        $this->logIn($caller);

        $this->json($method, $this->url($target).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame(
            404,
            '#[IsGranted] alone is a role-only check; the service must ask about the account itself.',
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('succeedingEndpoints')]
    public function testADelegatedAdministratorStillActsOnAnOrdinaryAccount(string $method, string $suffix, array $body, string $permission, int $status): void
    {
        $target = $this->createUser('ordinary');
        $this->logIn($this->createDelegate('delegate', $permission));

        $this->json($method, $this->url($target).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('succeedingEndpoints')]
    public function testASuperAdministratorStillActsOnAnotherSuperAdministrator(string $method, string $suffix, array $body, string $permission, int $status): void
    {
        $target = $this->createSuperAdmin('target');
        $this->logIn($this->createSuperAdmin('actor'));

        $this->json($method, $this->url($target).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame($status);
    }

    /**
     * The self-service routes ask for the current password. These do not, so pointing them at
     * your own account would turn a stolen session into the account.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('ownAccountEndpoints')]
    public function testCredentialResetsRefuseTheCallersOwnAccount(string $method, string $suffix, array $body): void
    {
        $caller = $this->createDelegate('self', PermissionCatalog::USER_UPDATE);
        $this->logIn($caller);

        $this->json($method, $this->url($caller).$suffix, $body, $this->csrfHeader());

        self::assertResponseStatusCodeSame(409);
    }

    /**
     * @return Generator<string, array{string, string, array<string, mixed>}>
     */
    public static function ownAccountEndpoints(): Generator
    {
        yield 'reset password' => ['POST', '/password', []];
        yield 'reset mfa' => ['POST', '/mfa/reset', []];
        yield 'require mfa' => ['PUT', '/mfa/required', ['required' => true]];
    }

    public function testASuperAdministratorIsRefusedTheirOwnCredentialResetToo(): void
    {
        $caller = $this->createSuperAdmin('self');
        $this->logIn($caller);

        $this->json('POST', $this->url($caller).'/password', [], $this->csrfHeader());

        self::assertResponseStatusCodeSame(409);
    }

    public function testDetailHonoursAnObjectLevelDeny(): void
    {
        $target = $this->createUser('hidden');
        $caller = $this->createDelegate('reader', PermissionCatalog::USER_READ);
        $this->grantOnObject($caller, User::class, $target->id(), PermissionCatalog::USER_READ, AclEffect::Deny);
        $this->logIn($caller);

        $this->json('GET', $this->url($target));

        self::assertResponseStatusCodeSame(404);
    }

    public function testDetailStillAnswersForAVisibleAccount(): void
    {
        $target = $this->createUser('visible');
        $this->logIn($this->createDelegate('reader', PermissionCatalog::USER_READ));

        $this->json('GET', $this->url($target));

        self::assertResponseIsSuccessful();
    }

    public function testDetailIsNotBoundedByTheCeiling(): void
    {
        // Reading is not acting: a reader may look at an administrator's profile, which is how
        // they would see what is held before deciding anything.
        $target = $this->createSuperAdmin('admin');
        $this->logIn($this->createDelegate('reader', PermissionCatalog::USER_READ));

        $this->json('GET', $this->url($target));

        self::assertResponseIsSuccessful();
    }

    public function testTheOnlyActiveSuperAdministratorCannotBeSuspended(): void
    {
        [$actor, $only] = $this->suspendedAdminAndTheOnlyActiveOne();

        try {
            self::getContainer()->get(ChangeUserStatusService::class)($only->id(), UserStatus::Suspended, $actor->id());
            self::fail('Suspending the last active super administrator must be refused.');
        } catch (AclException $e) {
            self::assertSame(ProblemKind::Conflict, $e->kind());
        }

        self::assertSame(UserStatus::Active, $this->reload($only)->status());
    }

    public function testTheOnlyActiveSuperAdministratorCannotBeErased(): void
    {
        [$actor, $only] = $this->suspendedAdminAndTheOnlyActiveOne();

        try {
            self::getContainer()->get(EraseUserService::class)($only->id(), $actor->id());
            self::fail('Erasing the last active super administrator must be refused.');
        } catch (AclException $e) {
            self::assertSame(ProblemKind::Conflict, $e->kind());
        }

        self::assertSame(UserStatus::Active, $this->reload($only)->status());
    }

    /**
     * Over HTTP the actor is always an active super administrator, who therefore always remains.
     * The guard is for the callers that are not: this models a suspended one whose session was
     * still open, which is exactly the case the guard exists to be independent of.
     *
     * @return array{User, User}
     */
    private function suspendedAdminAndTheOnlyActiveOne(): array
    {
        $actor = $this->createSuperAdmin('lapsed');
        $only = $this->createSuperAdmin('only');
        $actor->suspend();
        $this->em->flush();

        return [$actor, $only];
    }

    private function url(User $user): string
    {
        return '/api/v1/admin/users/'.$user->id()->toRfc4122();
    }
}
