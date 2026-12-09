<?php

declare(strict_types=1);

namespace App\Tests\Functional\Platform;

use App\Account\Domain\User;
use App\Tests\Functional\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Behind the ingress, the client is whoever the ingress says it is (ADR-0043).
 *
 * In production every request reaches the app from the shared Caddy ingress, which writes the
 * address it saw into X-Forwarded-For. Until ADR-0043 framework.yaml never read TRUSTED_PROXIES
 * (Symfony's default reads SYMFONY_TRUSTED_PROXIES), so getClientIp() returned the ingress for
 * everyone: every security_event row carried 172.18.0.4, and the IP-keyed rate limiter put all
 * users into one bucket.
 *
 * `.env.test` trusts 127.0.0.1, the address KernelBrowser uses as REMOTE_ADDR, so these
 * requests look exactly like ones arriving from the ingress. The trusted set is static on
 * Request and installed when setUp() boots the kernel, which is why the plain
 * Request::create() cases below see it too.
 */
final class ClientIpBehindIngressTest extends ApiTestCase
{
    private const string CLIENT = '203.0.113.7';

    public function testTheSecurityEventRecordsTheAddressTheIngressForwarded(): void
    {
        $user = $this->createUser('xff');

        $this->logInVia($user, self::CLIENT);

        self::assertSame(self::CLIENT, $this->lastLoginIp($user));
    }

    public function testAClientSuppliedPrefixDoesNotReplaceTheAddressTheIngressSaw(): void
    {
        // The ingress appends what it saw; anything left of that came from the client and is
        // whatever the client wanted it to be.
        $user = $this->createUser('xff-spoof');

        $this->logInVia($user, '198.51.100.9, '.self::CLIENT);

        self::assertSame(self::CLIENT, $this->lastLoginIp($user));
    }

    public function testTwoClientsBehindTheSameIngressAreTwoCallers(): void
    {
        // What the rate limiter keys on. Before ADR-0043 both resolved to the ingress, so one
        // client spending the login budget spent everyone's.
        self::assertSame('203.0.113.7', $this->viaIngress('203.0.113.7')->getClientIp());
        self::assertSame('203.0.113.8', $this->viaIngress('203.0.113.8')->getClientIp());
    }

    public function testAnUntrustedPeerCannotChooseItsAddress(): void
    {
        $request = Request::create('/api/v1/auth/me', server: [
            'REMOTE_ADDR' => '192.0.2.50',
            'HTTP_X_FORWARDED_FOR' => self::CLIENT,
        ]);

        self::assertSame('192.0.2.50', $request->getClientIp());
    }

    public function testForwardedProtoIsNotTrusted(): void
    {
        // Deliberately out of scope: trusting X-Forwarded-Proto would flip isSecure() and the
        // generated URLs, a change of its own.
        $request = Request::create('http://localhost/api/v1/auth/me', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        self::assertFalse($request->isSecure());
    }

    private function logInVia(User $user, string $forwardedFor): void
    {
        $this->json('POST', '/api/v1/auth/login', [
            'username' => $user->username(),
            'password' => self::PASSWORD,
        ], ['HTTP_X_FORWARDED_FOR' => $forwardedFor]);

        self::assertResponseIsSuccessful();
    }

    private function lastLoginIp(User $user): mixed
    {
        return $this->em->getConnection()->fetchOne(
            "SELECT ip_address FROM security_event WHERE type = 'login_succeeded' AND actor_id = :actor ORDER BY occurred_at DESC LIMIT 1",
            ['actor' => $user->id()->toRfc4122()],
        );
    }

    private function viaIngress(string $forwardedFor): Request
    {
        return Request::create('/api/v1/auth/login', 'POST', server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
        ]);
    }
}
