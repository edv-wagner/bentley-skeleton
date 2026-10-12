<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api;

use App\Api\Security\AuthCookies;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The cookie names follow app.cookie_prefix (ADR-0059), and the ADR-0031 rules survive the
 * derivation: `__Host-` on the two Path=/ cookies, never on the scoped refresh cookie.
 */
final class AuthCookiesTest extends TestCase
{
    public function testTheNamesFollowThePrefix(): void
    {
        $cookies = new AuthCookies('acme');

        self::assertSame('__Host-acme_at', $cookies->accessName());
        self::assertSame('acme_rt', $cookies->refreshName());
        self::assertSame('__Host-acme_csrf', $cookies->csrfName());
    }

    public function testTheIssuedCookiesCarryTheDerivedNames(): void
    {
        $cookies = new AuthCookies('acme');

        self::assertSame('__Host-acme_at', $cookies->access('t', 60)->getName());
        self::assertSame('acme_rt', $cookies->refresh('t', 60)->getName());
        self::assertSame('__Host-acme_csrf', $cookies->csrf('t', 60)->getName());
        self::assertSame(
            ['__Host-acme_at', 'acme_rt', '__Host-acme_csrf'],
            array_map(static fn (Cookie $cookie): string => $cookie->getName(), $cookies->cleared()),
        );
    }

    /**
     * A browser discards a `__Host-` cookie whose path is not `/`, which is the bug ADR-0031
     * records. Deriving the name must not reintroduce it.
     */
    public function testTheRefreshCookieIsScopedAndCarriesNoHostPrefix(): void
    {
        $refresh = (new AuthCookies('acme'))->refresh('t', 60);

        self::assertStringStartsNotWith('__Host-', $refresh->getName());
        self::assertSame('/api/v1/auth', $refresh->getPath());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPrefixes(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['fr sche'];
        yield 'upper case' => ['Bentley'];
        yield 'separator' => ['bentley;'];
        yield 'trailing newline' => ["bentley\n"];
    }

    /**
     * When the service is built, which is the first request that touches authentication — not
     * at boot. The prefix is a literal in services.yaml, so a broken one fails the functional
     * tests in CI long before a deploy (AuthenticationFlowTest pins the resulting names).
     */
    #[DataProvider('invalidPrefixes')]
    public function testAPrefixThatCannotBeACookieNameIsRefused(string $prefix): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AuthCookies($prefix);
    }
}
