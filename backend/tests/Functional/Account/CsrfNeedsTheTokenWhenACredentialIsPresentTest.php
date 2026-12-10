<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\User;
use App\Api\Security\AuthCookies;
use App\Shared\Infrastructure\Security\SodiumSecretBox;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;

/**
 * A missing CSRF cookie excuses a request only when no credential came with it (F-393559b017, X-5b3f7a5fb4).
 *
 * The double-submit check used to treat "no CSRF cookie" as "no session, nothing to protect" and
 * let the request through. That is true of a visitor with no cookies at all. It is false of a
 * browser holding an access cookie (the half-authenticated MFA window issued one with no CSRF
 * cookie) or a refresh cookie (one a sibling subdomain planted): the credential is sent
 * automatically, the proof that the page meant to send it is not, and the request still acted.
 */
final class CsrfNeedsTheTokenWhenACredentialIsPresentTest extends ApiTestCase
{
    public function testThePendingMfaLoginIssuesACsrfCookieSoItsVerifyRequestsAreProtected(): void
    {
        $this->pendingLoginOfAnEnrolledUser();

        $csrf = $this->client->getResponse()->headers->getCookies();
        $names = array_map(static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): string => $cookie->getName(), $csrf);

        self::assertContains(
            $this->authCookies->csrfName(),
            $names,
            'The access cookie of a pending login needs a CSRF cookie beside it, or its verify '
            .'endpoints cannot tell a forged request from the page\'s own.',
        );
        self::assertNotContains($this->authCookies->refreshName(), $names, 'Still no refresh cookie before the second factor.');
    }

    public function testAForgedVerifyDuringTheMfaWindowIsRefused(): void
    {
        $this->pendingLoginOfAnEnrolledUser();

        // What a cross-site request has: every cookie the browser attaches, and no way to read
        // the CSRF cookie in order to echo it into the header.
        $this->json('POST', '/api/v1/auth/mfa/verify', ['code' => '000000']);

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString(AuthCookies::CSRF_HEADER, $this->responseString('detail'));
    }

    public function testAnAccessCookieWithoutACsrfCookieIsRefusedOnAnUnsafeRequest(): void
    {
        $this->logIn($this->createUser('cookie-less'));
        $this->client->getCookieJar()->expire($this->authCookies->csrfName());

        $this->json('POST', '/api/v1/auth/logout-all');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAPlantedRefreshCookieWithoutACsrfCookieCannotStartASession(): void
    {
        $user = $this->createUser('victim-of-planting');
        $this->logIn($user);
        $refresh = $this->client->getCookieJar()->get($this->authCookies->refreshName(), '/api/v1/auth');
        self::assertNotNull($refresh);
        $planted = $refresh->getValue();

        // The browser of someone who is signed out, into which another origin placed a refresh
        // cookie of its own: no access cookie, no CSRF cookie, a valid refresh token.
        $jar = $this->client->getCookieJar();
        $jar->clear();
        $jar->set(new BrowserKitCookie($this->authCookies->refreshName(), $planted, null, '/api/v1/auth', 'localhost'));

        $this->json('POST', '/api/v1/auth/refresh');

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'No session cookie may be issued.');
    }

    public function testARequestWithNoCredentialAtAllStillGetsTheEndpointsOwnAnswer(): void
    {
        $this->json('POST', '/api/v1/auth/refresh');

        self::assertResponseStatusCodeSame(401, 'Nothing to protect, so the endpoint explains itself rather than CSRF refusing.');
    }

    public function testSigningInStillWorksWhenOnlyAStaleRefreshCookieIsLeftOver(): void
    {
        $user = $this->createUser('stale');
        $this->logIn($user);
        $refresh = $this->client->getCookieJar()->get($this->authCookies->refreshName(), '/api/v1/auth');
        self::assertNotNull($refresh);

        $jar = $this->client->getCookieJar();
        $jar->clear();
        $jar->set(new BrowserKitCookie($this->authCookies->refreshName(), $refresh->getValue(), null, '/api/v1/auth', 'localhost'));

        $this->json('POST', '/api/v1/auth/login', ['username' => $user->username(), 'password' => self::PASSWORD]);

        self::assertResponseIsSuccessful('A person who lost the CSRF cookie must still be able to sign in again.');
    }

    public function testSigningOutStillWorksWithoutACsrfCookie(): void
    {
        $this->logIn($this->createUser('stranded'));
        $this->client->getCookieJar()->expire($this->authCookies->csrfName());

        $this->json('POST', '/api/v1/auth/logout');

        self::assertResponseStatusCodeSame(204, 'A client stranded without its CSRF cookie must still be able to clear the rest.');
    }

    private function pendingLoginOfAnEnrolledUser(): User
    {
        $user = $this->createUser('pending-csrf');
        $user->beginTotpEnrollment((new SodiumSecretBox(base64_encode(random_bytes(32))))->encrypt('JBSWY3DPEHPK3PXP'));
        $user->confirmTotpEnrollment();
        $this->em->flush();

        $this->json('POST', '/api/v1/auth/login', ['username' => $user->username(), 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        self::assertSame('pending', $this->responseJson()['mfaRequired'] ?? null);

        return $user;
    }
}
