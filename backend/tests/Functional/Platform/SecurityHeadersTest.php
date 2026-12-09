<?php

declare(strict_types=1);

namespace App\Tests\Functional\Platform;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The headers SecurityHeadersSubscriber promises, read off a real response.
 *
 * An unauthenticated request on purpose: a 401 is what an attacker probing the API sees, and
 * the headers must be on it as much as on a successful response. The production image is
 * probed for HSTS separately by the deploy-smoke workflow, with the deployment's own max-age.
 */
final class SecurityHeadersTest extends WebTestCase
{
    public function testAnApiResponseCarriesTheSecurityHeaders(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/v1/auth/me');

        self::assertResponseStatusCodeSame(401);
        // .env.test sets SECURITY_HSTS_MAX_AGE=31536000. No `preload`: see the subscriber.
        self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('Referrer-Policy', 'strict-origin-when-cross-origin');
        self::assertResponseHeaderSame(
            'Content-Security-Policy',
            "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        );
    }
}
