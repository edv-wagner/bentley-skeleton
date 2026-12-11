<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Api\Security\AuthCookies;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;

/**
 * A refresh presents the CSRF token its session was issued with, not any matching pair (finding #55, ADR-0054).
 *
 * The double-submit check proves that the header equals the cookie. Both can be planted by
 * whoever can set cookies for the site, so equality alone says nothing about whether the token
 * belongs to the session whose refresh cookie is being used. The family therefore remembers a hash
 * of the CSRF token it handed out, and a refresh is refused when the token presented is another.
 */
final class RefreshIsBoundToTheSessionsCsrfTokenTest extends ApiTestCase
{
    private const string PLANTED = 'a-csrf-value-nobody-issued-for-this-session';

    public function testAMatchingPairThatWasNotIssuedForThisSessionIsRefused(): void
    {
        $this->logIn($this->createUser('planted-pair'));
        $refresh = $this->currentRefreshToken();

        $this->refreshWith($refresh, self::PLANTED);

        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'No session cookie may be issued.');
    }

    public function testARefusedPairDoesNotConsumeTheTokenOrEndTheFamily(): void
    {
        $this->logIn($this->createUser('not-consumed'));
        $refresh = $this->currentRefreshToken();
        $issued = $this->currentCsrfToken();

        $this->refreshWith($refresh, self::PLANTED);
        self::assertResponseStatusCodeSame(401);

        $this->refreshWith($refresh, $issued);
        self::assertResponseStatusCodeSame(204, 'A mismatch is a refusal, not reuse: the real client must still be able to refresh.');
    }

    public function testTheTokenIssuedWithTheSessionIsAccepted(): void
    {
        $this->logIn($this->createUser('own-pair'));

        $this->refreshWith($this->currentRefreshToken(), $this->currentCsrfToken());

        self::assertResponseStatusCodeSame(204);
    }

    public function testEachRotationIssuesANewCsrfTokenAndBindsTheSuccessorToIt(): void
    {
        $this->logIn($this->createUser('rotating-pair'));
        $firstCsrf = $this->currentCsrfToken();

        $this->refreshWith($this->currentRefreshToken(), $firstCsrf);
        self::assertResponseStatusCodeSame(204);
        $secondRefresh = $this->currentRefreshToken();
        $secondCsrf = $this->currentCsrfToken();
        self::assertNotSame($firstCsrf, $secondCsrf, 'The CSRF token rotates with the refresh token.');

        $this->refreshWith($secondRefresh, $firstCsrf);
        self::assertResponseStatusCodeSame(401, 'The successor is bound to the new token; the previous one no longer belongs to it.');

        $this->refreshWith($secondRefresh, $secondCsrf);
        self::assertResponseStatusCodeSame(204);
    }

    public function testASessionStartedBeforeTheBindingExistedStillRefreshesAndIsBoundFromThen(): void
    {
        $this->logIn($this->createUser('legacy-family'));
        $refresh = $this->currentRefreshToken();

        // A family issued before the column existed has no hash. Refusing it would sign out
        // everyone on deploy; accepting it is bounded by the 30 days such a token can live.
        $this->em->getConnection()->executeStatement('UPDATE refresh_token SET csrf_hash = NULL');

        $this->refreshWith($refresh, self::PLANTED);
        self::assertResponseStatusCodeSame(204);

        $this->refreshWith($this->currentRefreshToken(), self::PLANTED);
        self::assertResponseStatusCodeSame(401, 'From the first rotation on, the family is bound to the token it was handed.');
    }

    public function testTheHashIsStoredAndTheTokenIsNot(): void
    {
        $this->logIn($this->createUser('hash-only'));
        $csrf = $this->currentCsrfToken();

        $stored = $this->em->getConnection()->fetchFirstColumn('SELECT csrf_hash FROM refresh_token');

        self::assertContains(hash('sha256', $csrf), $stored);
        self::assertNotContains($csrf, $stored);
    }

    private function refreshWith(string $refreshToken, string $csrfToken): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();
        $jar->set(new BrowserKitCookie($this->authCookies->refreshName(), $refreshToken, null, '/api/v1/auth', 'localhost'));
        $jar->set(new BrowserKitCookie($this->authCookies->csrfName(), $csrfToken, null, '/', 'localhost'));

        $this->json('POST', '/api/v1/auth/refresh', headers: [
            'HTTP_'.str_replace('-', '_', strtoupper(AuthCookies::CSRF_HEADER)) => $csrfToken,
        ]);
    }

    private function currentRefreshToken(): string
    {
        $cookie = $this->client->getCookieJar()->get($this->authCookies->refreshName(), '/api/v1/auth');
        self::assertNotNull($cookie, 'No refresh cookie was set.');

        return $cookie->getValue();
    }

    private function currentCsrfToken(): string
    {
        $cookie = $this->client->getCookieJar()->get($this->authCookies->csrfName());
        self::assertNotNull($cookie, 'No CSRF cookie was set.');

        return $cookie->getValue();
    }
}
