<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\User;
use App\Acl\Domain\PermissionCatalog;
use App\Tests\Functional\ApiTestCase;
use OTPHP\TOTP;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * An access token minted before a revocation stops working on the very next request (ADR-0048).
 *
 * ADR-0002 accepted a ten-minute window in which a stolen access token outlives the thing that
 * should have ended it. Suspension, "sign out everywhere", an administrator's password or MFA
 * reset and a password change all end the *refresh* side of a session; these tests hold the
 * *access* side to the same standard, by replaying a cookie captured before the event.
 *
 * Every test replays a cookie jar saved BEFORE the revocation, against an endpoint that needs
 * only a valid access token. Without the marker the token verifies on its signature alone and
 * every one of these answers 200.
 */
final class TokenRevocationTakesEffectImmediatelyTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    private const string NEW_PASSWORD = 'a-completely-different-passphrase-77';

    public function testASuspendedUsersAccessTokenStopsWorking(): void
    {
        $target = $this->createUser('suspended');
        $stolen = $this->signInAndKeepCookies($target);

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('PATCH', $this->adminUrl($target, 'status'), ['status' => 'suspended'], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->replay($stolen);

        self::assertResponseStatusCodeSame(401, 'a suspended account must not keep a working access token');
    }

    public function testSignOutEverywhereEndsTheAccessTokenOfAnotherDevice(): void
    {
        $user = $this->createUser('everywhere');
        $otherDevice = $this->signInAndKeepCookies($user);

        $this->logOut();
        $this->logIn($user);
        $this->json('POST', '/api/v1/auth/logout-all', [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->replay($otherDevice);

        self::assertResponseStatusCodeSame(401, 'logout-all must also end access tokens already issued');
    }

    public function testAnAdministratorsSessionRevocationEndsTheTargetsAccessToken(): void
    {
        $target = $this->createUser('revoked');
        $stolen = $this->signInAndKeepCookies($target);

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('POST', $this->adminUrl($target, 'sessions/revoke'), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->replay($stolen);

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnAdministratorsPasswordResetEndsTheTargetsAccessToken(): void
    {
        $target = $this->createUser('reset');
        $stolen = $this->signInAndKeepCookies($target);

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('POST', $this->adminUrl($target, 'password'), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->replay($stolen);

        self::assertResponseStatusCodeSame(401, 'the credential was reset, so what it minted must stop working');
    }

    public function testAnAdministratorsMfaResetEndsTheTargetsAccessToken(): void
    {
        $target = $this->createUser('mfa-reset');
        $this->enrolAndConfirm($target);
        $stolen = $this->cookiesOfTheCurrentSession();

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('POST', $this->adminUrl($target, 'mfa/reset'), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->replay($stolen);

        self::assertResponseStatusCodeSame(401, 'an amr:totp token must not outlive the factor it proved');
    }

    public function testChangingYourPasswordEndsEverySessionButTheOneYouAreUsing(): void
    {
        $user = $this->createUser('changer');
        $otherDevice = $this->signInAndKeepCookies($user);

        // A password change spares the second it happens in, because the session it re-issues
        // is minted in that same second (ADR-0048). The stolen token therefore has to be older
        // than that second, as a real one is; without this the test would pass or fail on
        // whether the two requests happened to straddle a second boundary.
        sleep(1);

        $this->logOut();
        $this->logIn($user);
        $this->json('POST', '/api/v1/auth/change-password', [
            'currentPassword' => self::PASSWORD,
            'newPassword' => self::NEW_PASSWORD,
        ], $this->csrfHeader());
        self::assertResponseStatusCodeSame(204);

        // The session that changed the password carries on, including past its next refresh:
        // it was re-issued, not merely left alone.
        $this->json('GET', '/api/v1/auth/me');
        self::assertResponseIsSuccessful('the session that changed the password must keep working');
        $this->json('POST', '/api/v1/auth/refresh', [], $this->csrfHeader());
        self::assertResponseStatusCodeSame(204, 'and so must its refresh token');

        // The other device loses both halves of its session.
        $this->replay($otherDevice);
        self::assertResponseStatusCodeSame(401, 'a stolen access token must not survive the password change');

        // Without the access cookie: presented alongside it, the revoked access token would
        // answer 401 first and this would prove nothing about the refresh token.
        $this->replay($otherDevice, 'POST', '/api/v1/auth/refresh', withAccessCookie: false);
        self::assertResponseStatusCodeSame(401, 'a stolen refresh token must not survive the password change');
    }

    /**
     * A challenge token travels in the access cookie, so it is held to the same marker: a
     * password reset that lands between the password step and the code must not leave the
     * attacker a 30-day session to exchange the pending challenge for.
     */
    public function testAPendingMfaChallengeCannotBeExchangedAfterAPasswordReset(): void
    {
        $target = $this->createUser('challenged');
        ['secret' => $secret] = $this->enrolAndConfirm($target);

        $this->logOut();
        $this->json('POST', '/api/v1/auth/login', ['username' => $target->username(), 'password' => self::PASSWORD]);
        self::assertSame('pending', $this->responseJson()['mfaRequired'] ?? null);
        $challenge = $this->cookiesOfTheCurrentSession();

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('POST', $this->adminUrl($target, 'password'), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        // A step after enrolment: the revoked challenge is the only thing that may refuse this code.
        $this->nextTimeStep();
        $this->replay($challenge, 'POST', '/api/v1/auth/mfa/verify', ['code' => $this->totpCode($secret)]);

        self::assertResponseStatusCodeSame(401, 'a challenge issued before the reset must not become a session');
        self::assertNull($this->refreshCookieValue(), 'no refresh family may be opened by a revoked challenge');
    }

    /**
     * The control for the tests below: the same exchange, with nothing revoked, succeeds. Without
     * it a 401 further down could be the code or the clock refusing, not the revocation.
     */
    public function testAnUntouchedPendingChallengeIsExchangedForASession(): void
    {
        ['challenge' => $challenge, 'secret' => $secret] = $this->challengeOfAnEnrolledUser('untouched');

        $this->nextTimeStep();
        $this->replay($challenge, 'POST', '/api/v1/auth/mfa/verify', ['code' => $this->totpCode($secret)]);

        self::assertResponseIsSuccessful('the exchange itself must work, or the refusals below prove nothing');
        self::assertNotNull($this->refreshCookieValue());
    }

    /**
     * The owner changes their own password, which sets the marker to the CURRENT second rather
     * than the next (ADR-0048), so a challenge issued in an earlier second is behind it.
     */
    public function testAPendingMfaChallengeCannotBeExchangedAfterTheOwnerChangesTheirPassword(): void
    {
        ['owner' => $owner, 'challenge' => $challenge, 'secret' => $secret] = $this->challengeOfAnEnrolledUser('own-change');

        // The marker of a password change spares the second it happens in; the challenge has to be
        // older than that second, as a real one is (see testChangingYourPasswordEnds...).
        sleep(1);
        $this->replay($owner, 'POST', '/api/v1/auth/change-password', [
            'currentPassword' => self::PASSWORD,
            'newPassword' => self::NEW_PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(204);

        $this->assertChallengeIsRefused($challenge, $secret, 'a challenge issued before the owner changed the password must not become a session');
    }

    public function testAPendingMfaChallengeCannotBeExchangedAfterTheOwnerSignsOutEverywhere(): void
    {
        ['owner' => $owner, 'challenge' => $challenge, 'secret' => $secret] = $this->challengeOfAnEnrolledUser('own-logout-all');

        $this->replay($owner, 'POST', '/api/v1/auth/logout-all');
        self::assertResponseIsSuccessful();

        $this->assertChallengeIsRefused($challenge, $secret, 'sign out everywhere must also end a pending challenge');
    }

    public function testAPendingMfaChallengeCannotBeExchangedAfterTheAccountIsSuspended(): void
    {
        ['user' => $user, 'challenge' => $challenge, 'secret' => $secret] = $this->challengeOfAnEnrolledUser('suspended-challenge');

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('PATCH', $this->adminUrl($user, 'status'), ['status' => 'suspended'], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->assertChallengeIsRefused($challenge, $secret, 'a suspended account must not turn a challenge into a session');
    }

    public function testAPendingMfaChallengeCannotBeExchangedAfterAnAdministratorRevokesTheSessions(): void
    {
        ['user' => $user, 'challenge' => $challenge, 'secret' => $secret] = $this->challengeOfAnEnrolledUser('admin-revoked');

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('POST', $this->adminUrl($user, 'sessions/revoke'), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->assertChallengeIsRefused($challenge, $secret, 'an administrator ending the sessions must also end a pending challenge');
    }

    public function testAPendingMfaChallengeCannotBeExchangedAfterAnAdministratorResetsTheSecondFactor(): void
    {
        ['user' => $user, 'challenge' => $challenge, 'secret' => $secret] = $this->challengeOfAnEnrolledUser('admin-mfa-reset');

        $this->logOut();
        $this->logIn($this->delegate());
        $this->json('POST', $this->adminUrl($user, 'mfa/reset'), [], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        $this->assertChallengeIsRefused($challenge, $secret, 'the factor the challenge was waiting for no longer exists');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * An enrolled user who holds a full session ("the owner") and for whom a password login has
     * produced a pending challenge ("the challenge", as an attacker who knows the password has).
     *
     * @return array{user: User, owner: list<Cookie>, challenge: list<Cookie>, secret: string}
     */
    private function challengeOfAnEnrolledUser(string $name): array
    {
        $user = $this->createUser($name);
        ['secret' => $secret] = $this->enrolAndConfirm($user);
        $owner = $this->cookiesOfTheCurrentSession();

        $this->logOut();
        $this->json('POST', '/api/v1/auth/login', ['username' => $user->username(), 'password' => self::PASSWORD]);
        self::assertSame('pending', $this->responseJson()['mfaRequired'] ?? null);
        $challenge = $this->cookiesOfTheCurrentSession();
        $this->logOut();

        return ['user' => $user, 'owner' => $owner, 'challenge' => $challenge, 'secret' => $secret];
    }

    /**
     * @param list<Cookie> $challenge
     */
    private function assertChallengeIsRefused(array $challenge, string $secret, string $message): void
    {
        // A step after enrolment: the revoked challenge is the only thing that may refuse this code.
        $this->nextTimeStep();
        $this->replay($challenge, 'POST', '/api/v1/auth/mfa/verify', ['code' => $this->totpCode($secret)]);

        self::assertResponseStatusCodeSame(401, $message);
        self::assertNull($this->refreshCookieValue(), 'no refresh family may be opened by a revoked challenge');
    }

    /**
     * @return list<Cookie>
     */
    private function signInAndKeepCookies(User $user): array
    {
        $this->logIn($user);

        return $this->cookiesOfTheCurrentSession();
    }

    /**
     * @return list<Cookie>
     */
    private function cookiesOfTheCurrentSession(): array
    {
        return array_values($this->client->getCookieJar()->all());
    }

    /**
     * Present a cookie jar captured earlier, as a client that kept it would.
     *
     * @param list<Cookie>         $cookies
     * @param array<string, mixed> $body
     */
    private function replay(array $cookies, string $method = 'GET', string $uri = '/api/v1/auth/me', array $body = [], bool $withAccessCookie = true): void
    {
        $this->logOut();

        foreach ($cookies as $cookie) {
            if (!$withAccessCookie && $cookie->getName() === $this->authCookies->accessName()) {
                continue;
            }

            $this->client->getCookieJar()->set($cookie);
        }

        $this->json($method, $uri, $body, $this->csrfHeader());
    }

    private function refreshCookieValue(): ?string
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $this->authCookies->refreshName()) {
                return $cookie->getValue();
            }
        }

        return null;
    }

    private function adminUrl(User $target, string $suffix): string
    {
        return \sprintf('/api/v1/admin/users/%s/%s', $target->id()->toRfc4122(), $suffix);
    }

    private function delegate(): User
    {
        return $this->createDelegate('revoker', PermissionCatalog::USER_UPDATE);
    }

    /**
     * The authenticator app's code for the current instant of the TOTP clock.
     *
     * That clock is the framework clock, which a test can freeze and move without touching the
     * application's own clock (which stamps the JWT `iat` the JWT library checks against real
     * time). Frozen, the code cannot roll over to the next step in the middle of a test.
     */
    private function totpCode(string $secret): string
    {
        \assert('' !== $secret);

        return TOTP::createFromSecret($secret, $this->totpClock())->now();
    }

    /**
     * Move to the next 30-second step. A code that was accepted is never accepted again (RFC 6238
     * section 5.2), so a test that performs a second successful check must be a step later.
     */
    private function nextTimeStep(): void
    {
        $this->totpClock()->sleep(30);
    }

    private function totpClock(): MockClock
    {
        if (!Clock::get() instanceof MockClock) {
            self::mockTime();
        }

        $clock = Clock::get();
        \assert($clock instanceof MockClock);

        return $clock;
    }

    /**
     * @return array{secret: string}
     */
    private function enrolAndConfirm(User $user): array
    {
        $this->logIn($user);

        $this->json('POST', '/api/v1/account/mfa/enrol', [], $this->csrfHeader());
        self::assertResponseIsSuccessful();
        $secret = $this->responseString('secret');

        $this->json('POST', '/api/v1/account/mfa/confirm', ['code' => $this->totpCode($secret)], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        return ['secret' => $secret];
    }
}
