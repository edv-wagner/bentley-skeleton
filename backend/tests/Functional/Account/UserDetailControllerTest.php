<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\User;
use App\Acl\Domain\PermissionCatalog;
use App\Tests\Functional\ApiTestCase;

/**
 * The single-user endpoints: detail, username edit, session revocation.
 */
final class UserDetailControllerTest extends ApiTestCase
{
    private const string ROLE = 'ROLE_TEST_USER_EDITOR';

    public function testDetailRejectsAnAnonymousCaller(): void
    {
        $this->json('GET', '/api/v1/admin/users/'.$this->createUser('target')->id()->toRfc4122());

        self::assertResponseStatusCodeSame(401);
    }

    public function testDetailRejectsACallerWithoutThePermission(): void
    {
        $this->logIn($this->createUser('nobody'));

        $this->json('GET', '/api/v1/admin/users/'.$this->createUser('target')->id()->toRfc4122());

        self::assertResponseStatusCodeSame(403);
    }

    public function testDetailNeverExposesSecrets(): void
    {
        $target = $this->createUser('target');
        $this->logIn($this->editor());

        $this->json('GET', '/api/v1/admin/users/'.$target->id()->toRfc4122());

        self::assertResponseIsSuccessful();
        $body = $this->responseJson();

        self::assertSame($target->username(), $body['username']);
        self::assertArrayNotHasKey('passwordHash', $body);
        self::assertArrayNotHasKey('totpSecretEncrypted', $body);
    }

    /**
     * The question an administrator actually arrives with: not "what roles?" but "what can
     * they do?". Those differ whenever a group carries a role, which is the normal case — and
     * the list must come from the resolver, not be reassembled here (INV-19).
     */
    public function testDetailReportsPermissionsInheritedThroughARole(): void
    {
        $target = $this->createUser('target');
        $this->assignRole($target, self::ROLE);
        $this->grantRolePermission(self::ROLE, PermissionCatalog::AUDIT_READ);

        $this->logIn($this->editor());
        $this->json('GET', '/api/v1/admin/users/'.$target->id()->toRfc4122());

        self::assertResponseIsSuccessful();

        self::assertContains(self::ROLE, $this->responseList('access.roles'));
        self::assertContains(
            PermissionCatalog::AUDIT_READ,
            $this->responseList('access.effectivePermissions'),
        );
    }

    public function testItRefusesAMissingUser(): void
    {
        $this->logIn($this->editor());

        $this->json('GET', '/api/v1/admin/users/01920000-0000-7000-8000-000000000000');

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * An administrator can rename a user. The new username is the identity from the next request.
     */
    public function testItChangesTheUsername(): void
    {
        $target = $this->createUser('target');
        $this->logIn($this->editor());
        $newUsername = 'moved-'.bin2hex(random_bytes(4));

        $this->json(
            'PATCH',
            '/api/v1/admin/users/'.$target->id()->toRfc4122(),
            ['username' => $newUsername],
            $this->csrfHeader(),
        );

        self::assertResponseIsSuccessful();
        self::assertSame($newUsername, $this->responseJson()['username']);

        $reloaded = $this->reload($target);
        self::assertSame($newUsername, $reloaded->username());
    }

    public function testItRefusesAUsernameAlreadyInUse(): void
    {
        $target = $this->createUser('target');
        $other = $this->createUser('other');
        $this->logIn($this->editor());

        $this->json(
            'PATCH',
            '/api/v1/admin/users/'.$target->id()->toRfc4122(),
            ['username' => $other->username()],
            $this->csrfHeader(),
        );

        self::assertResponseStatusCodeSame(409);
    }

    public function testRevokingSessionsEndsThemWithoutSuspendingTheAccount(): void
    {
        $target = $this->createUser('target');
        $this->logIn($target);
        $targetCookies = $this->client->getCookieJar()->all();

        $this->logOut();
        $this->logIn($this->editor());
        $this->json(
            'POST',
            '/api/v1/admin/users/'.$target->id()->toRfc4122().'/sessions/revoke',
            [],
            $this->csrfHeader(),
        );

        self::assertResponseIsSuccessful();
        self::assertGreaterThanOrEqual(1, $this->responseJson()['sessionsRevoked']);

        // The session is gone…
        $this->logOut();
        foreach ($targetCookies as $cookie) {
            // Without the access cookie: a revoked access token is refused before the refresh
            // endpoint is reached (ADR-0048), which would leave this test proving nothing
            // about the refresh token it is here to check.
            if ($cookie->getName() !== $this->authCookies->accessName()) {
                $this->client->getCookieJar()->set($cookie);
            }
        }
        $this->json('POST', '/api/v1/auth/refresh', [], $this->csrfHeader());
        self::assertResponseStatusCodeSame(401);

        // …but the account is untouched, so they can simply sign in again.
        $this->logOut();
        $this->logIn($this->reload($target));
    }

    private function editor(): User
    {
        $caller = $this->createUser('user-editor');
        $this->assignRole($caller, self::ROLE);
        $this->grantRolePermission(self::ROLE, PermissionCatalog::USER_READ);
        $this->grantRolePermission(self::ROLE, PermissionCatalog::USER_UPDATE);

        return $caller;
    }
}
