<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\RefreshToken;
use App\Account\Domain\RefreshTokenRepository;
use App\Account\Domain\User;
use App\Acl\Domain\PermissionCatalog;
use App\Shared\Domain\TokenHash;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Uid\Uuid;

/**
 * A refresh family that began before the account's sessions were ended cannot be renewed.
 *
 * Revoking sessions is a bulk UPDATE over the rows that exist when it runs. A token inserted by
 * a request that was already in flight (a rotation, or a login that verified the old password)
 * lands after it, with `revoked_at` NULL, and would keep refreshing for 30 days. Atomicity of
 * those requests is a separate matter; what is tested here is that such a token is refused when
 * it is next presented, whatever put it there (ADR-0048).
 *
 * The late row is inserted directly, which is what the race leaves behind: a token that exists,
 * is unrevoked and unused, and belongs to a session the owner already ended.
 */
final class RefreshRefusesSessionsThatPredateARevocationTest extends ApiTestCase
{
    public function testASuccessorThatEscapedRevokeAllIsRefused(): void
    {
        $user = $this->createUser('escaped');
        $this->logIn($user);
        $original = $this->refreshTokenOf($user, $this->currentRefreshCookie());

        $this->revokeEverythingOf($user);

        // The rotation that was in flight: same family as the revoked token, inserted after.
        $plaintext = $this->insertToken($user, $original->familyId());

        $this->presentRefreshToken($plaintext);

        self::assertResponseStatusCodeSame(401, 'a family begun before revoke-all must not outlive it');
    }

    public function testASessionOpenedInTheSecondOfTheResetIsRefused(): void
    {
        $user = $this->createUser('raced');

        $this->revokeEverythingOf($user);

        // The login that verified the old password and finished after the reset: a family of
        // its own, created in the second the reset happened.
        $plaintext = $this->insertToken($user, null);

        $this->presentRefreshToken($plaintext);

        self::assertResponseStatusCodeSame(401, 'a session opened as the reset landed must not survive it');
    }

    public function testASessionOpenedAfterTheRevocationWorks(): void
    {
        $user = $this->createUser('later');

        $this->revokeEverythingOf($user);

        // The marker is the start of the next full second; a sign-in at or after it is a new
        // session, and the account is not locked out of its own recovery.
        sleep(1);

        $this->logOut();
        $this->logIn($user);
        $this->json('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful('an access token issued after the revocation is accepted');

        $this->json('POST', '/api/v1/auth/refresh', [], $this->csrfHeader());
        self::assertResponseStatusCodeSame(204, 'and so is the refresh token of that session');
    }

    // ------------------------------------------------------------------ helpers

    private function revokeEverythingOf(User $target): void
    {
        $cookies = array_values($this->client->getCookieJar()->all());

        $this->logOut();
        $this->logIn($this->createDelegate('revoker', PermissionCatalog::USER_UPDATE));
        $this->json('POST', \sprintf('/api/v1/admin/users/%s/sessions/revoke', $target->id()->toRfc4122()), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->logOut();

        foreach ($cookies as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
    }

    private function insertToken(User $user, ?Uuid $familyId): string
    {
        $plaintext = bin2hex(random_bytes(24));
        $now = $this->clock->now();

        $this->em->persist(new RefreshToken(
            tokenHash: TokenHash::of($plaintext)->value,
            user: $this->reload($user),
            createdAt: $now,
            expiresAt: $now->modify('+30 days'),
            familyId: $familyId,
        ));
        $this->em->flush();

        return $plaintext;
    }

    /** Present exactly one refresh cookie, as a client that kept nothing else would. */
    private function presentRefreshToken(string $plaintext): void
    {
        $csrf = bin2hex(random_bytes(8));

        $jar = $this->client->getCookieJar();
        $jar->clear();
        $jar->set(new Cookie($this->authCookies->refreshName(), $plaintext, null, '/api/v1/auth', 'localhost'));
        $jar->set(new Cookie($this->authCookies->csrfName(), $csrf, null, '/', 'localhost'));

        $this->json('POST', '/api/v1/auth/refresh', [], ['HTTP_X_CSRF_TOKEN' => $csrf]);
    }

    private function currentRefreshCookie(): string
    {
        $cookie = $this->client->getCookieJar()->get($this->authCookies->refreshName(), '/api/v1/auth');
        self::assertNotNull($cookie);

        return $cookie->getValue();
    }

    private function refreshTokenOf(User $user, string $plaintext): RefreshToken
    {
        $token = self::getContainer()->get(RefreshTokenRepository::class)->findByHash(TokenHash::of($plaintext)->value);
        self::assertInstanceOf(RefreshToken::class, $token);
        self::assertTrue($token->user()->id()->equals($user->id()));

        return $token;
    }
}
