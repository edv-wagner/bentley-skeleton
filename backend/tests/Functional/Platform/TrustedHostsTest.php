<?php

declare(strict_types=1);

namespace App\Tests\Functional\Platform;

use App\Tests\Functional\ApiTestCase;

/**
 * Only the configured host names reach the application (FD-114).
 *
 * framework.yaml never read TRUSTED_HOSTS (Symfony's default reads SYMFONY_TRUSTED_HOSTS), so
 * any Host header was accepted: `Host: evil.example` reached the controllers and came back
 * 401. A forged Host is how a password-reset or document link ends up pointing at someone
 * else's server, and how a shared cache gets poisoned.
 *
 * `.env.test` sets TRUSTED_HOSTS to `^app\.example$`, the shape production uses: one real
 * domain. Loopback stays allowed regardless, because every internal caller (healthchecks,
 * bin/install, the deploy smoke) asks http://127.0.0.1/ — and refusing those would make the
 * next deploy abort on an "unhealthy" container.
 */
final class TrustedHostsTest extends ApiTestCase
{
    public function testAForeignHostIsRefusedBeforeAnyControllerRuns(): void
    {
        $this->json('GET', '/api/v1/auth/me', headers: ['HTTP_HOST' => 'evil.example']);

        // 400, not 401: authentication never ran. Before FD-114 this was 401.
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheConfiguredHostReachesTheApplication(): void
    {
        $this->json('GET', '/api/v1/auth/me', headers: ['HTTP_HOST' => 'app.example']);

        // 401 is the controller's answer to an anonymous caller: the request got through.
        self::assertResponseStatusCodeSame(401);
    }

    public function testThePortDoesNotMatter(): void
    {
        $this->json('GET', '/api/v1/auth/me', headers: ['HTTP_HOST' => 'app.example:8443']);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheHostPatternIsAnchored(): void
    {
        // `app.example.evil.example` contains the trusted name; an unanchored pattern would let
        // it through, and anyone can register such a name.
        $this->json('GET', '/api/v1/auth/me', headers: ['HTTP_HOST' => 'app.example.evil.example']);
        self::assertResponseStatusCodeSame(400);

        $this->json('GET', '/api/v1/auth/me', headers: ['HTTP_HOST' => 'evil-app.example']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheHealthcheckOnLoopbackKeepsWorking(): void
    {
        // Exactly what compose.prod.yaml's healthcheck and bin/install send.
        $this->json('GET', '/health/live', headers: ['HTTP_HOST' => '127.0.0.1']);
        self::assertResponseIsSuccessful();

        $this->json('GET', '/health/live', headers: ['HTTP_HOST' => '127.0.0.1:80']);
        self::assertResponseIsSuccessful();

        $this->json('GET', '/health/live', headers: ['HTTP_HOST' => 'localhost']);
        self::assertResponseIsSuccessful();
    }

    public function testAHealthProbeWithAForeignHostIsRefusedToo(): void
    {
        // Loopback is allowed by name, not because health endpoints are exempt.
        $this->json('GET', '/health/live', headers: ['HTTP_HOST' => 'evil.example']);

        self::assertResponseStatusCodeSame(400);
    }

    public function testAForwardedHostCannotReplaceTheRealOne(): void
    {
        // The request comes from a trusted proxy (127.0.0.1, see .env.test), yet
        // X-Forwarded-Host must not count: only X-Forwarded-For is trusted (FD-113). Otherwise
        // a client could pass the check with the real Host and smuggle its own in this header.
        $this->json('GET', '/api/v1/auth/me', headers: [
            'HTTP_HOST' => 'app.example',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ]);

        self::assertResponseStatusCodeSame(401);
        self::assertSame('app.example', $this->client->getRequest()->getHost());
    }
}
