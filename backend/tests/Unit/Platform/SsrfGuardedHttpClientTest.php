<?php

declare(strict_types=1);

namespace App\Tests\Unit\Platform;

use App\Platform\Infrastructure\Http\SsrfGuardedHttpClient;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The SSRF guard refuses non-public destinations and connects to the address it checked.
 *
 * Two defects, one test class: the address filter missed IANA special-purpose ranges
 * (F-9368b9d1ad), and the guard resolved the name once to check it and let the transport
 * resolve it a second time to connect, so a name that changes its answer between the two
 * lookups reached an address the check never saw (F-cbb79c29c5, DNS rebinding).
 */
final class SsrfGuardedHttpClientTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPublicAddresses(): iterable
    {
        yield 'loopback' => ['127.0.0.1'];
        yield 'rfc1918 10/8' => ['10.1.2.3'];
        yield 'rfc1918 172.16/12' => ['172.20.0.5'];
        yield 'rfc1918 192.168/16' => ['192.168.1.1'];
        yield 'link-local metadata' => ['169.254.169.254'];
        yield 'shared address space (CGNAT) low' => ['100.64.0.1'];
        yield 'shared address space (CGNAT) high' => ['100.127.255.254'];
        yield 'IETF protocol assignments 192.0.0.0/24' => ['192.0.0.8'];
        yield 'TEST-NET-1' => ['192.0.2.10'];
        yield 'benchmarking 198.18.0.0/15' => ['198.19.0.1'];
        yield 'TEST-NET-2' => ['198.51.100.7'];
        yield 'TEST-NET-3' => ['203.0.113.9'];
        yield 'multicast' => ['224.0.0.1'];
        yield 'reserved 240/4' => ['240.0.0.1'];
        yield 'limited broadcast' => ['255.255.255.255'];
        yield 'this network' => ['0.0.0.0'];
        yield 'ipv6 loopback' => ['[::1]'];
        yield 'ipv6 unspecified' => ['[::]'];
        yield 'ipv6 unique local' => ['[fd00::1]'];
        yield 'ipv6 link-local' => ['[fe80::1]'];
        yield 'ipv6 NAT64 well-known prefix' => ['[64:ff9b::a00:1]'];
        yield 'ipv6 NAT64 local-use prefix' => ['[64:ff9b:1::1]'];
        yield 'ipv6 discard-only' => ['[100::1]'];
        yield 'ipv6 Teredo and protocol assignments' => ['[2001::1]'];
        yield 'ipv6 documentation' => ['[2001:db8::1]'];
        yield 'ipv6 6to4' => ['[2002:c000:204::1]'];
        yield 'ipv6 multicast' => ['[ff02::1]'];
        yield 'ipv4-mapped private' => ['[::ffff:10.0.0.1]'];
        yield 'ipv4-mapped loopback in hex' => ['[::ffff:7f00:1]'];
    }

    #[DataProvider('nonPublicAddresses')]
    public function testItRefusesANonPublicLiteralAddress(string $host): void
    {
        $reached = false;
        $guard = $this->guard(static function () use (&$reached): MockResponse {
            $reached = true;

            return new MockResponse('');
        });

        try {
            $guard->request('GET', 'http://'.$host.'/');
            self::fail('The guard let a non-public address through.');
        } catch (TransportException) {
            self::assertFalse($reached, 'The request must be refused before it reaches the transport.');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicAddresses(): iterable
    {
        yield 'a public ipv4' => ['93.184.216.34'];
        yield 'public just outside CGNAT' => ['100.128.0.1'];
        yield 'public just before CGNAT' => ['100.63.255.255'];
        yield 'public 172.32.x' => ['172.32.0.1'];
        yield 'public ipv6' => ['[2606:2800:220:1:248:1893:25c8:1946]'];
        yield 'ipv4-mapped public' => ['[::ffff:93.184.216.34]'];
    }

    #[DataProvider('publicAddresses')]
    public function testItAllowsAPublicLiteralAddress(string $host): void
    {
        $guard = $this->guard(static fn (): MockResponse => new MockResponse(''));

        self::assertSame(200, $guard->request('GET', 'http://'.$host.'/')->getStatusCode());
    }

    public function testItConnectsToTheAddressItChecked(): void
    {
        // A name that answers with a public address for the check and a private one for the
        // next lookup: classic DNS rebinding. The fake resolver is consulted once per call, as
        // the real lookup would be by the transport's own resolution.
        $answers = [['93.184.216.34'], ['10.0.0.5']];
        $lookups = 0;
        $seen = [];
        $guard = $this->guard(
            static function (string $method, string $url, array $options) use (&$seen): MockResponse {
                $seen = $options;

                return new MockResponse('');
            },
            static function () use (&$answers, &$lookups): array {
                ++$lookups;

                return array_shift($answers) ?? ['10.0.0.5'];
            },
        );

        $guard->request('GET', 'https://rebind.example.test/hook');

        self::assertSame(1, $lookups, 'The name must be resolved exactly once.');
        self::assertSame(
            ['rebind.example.test' => '93.184.216.34'],
            $seen['resolve'] ?? null,
            'The transport must be told to connect to the address that was checked.',
        );
    }

    public function testItPinsTheCheckedAddressAgainstACallerSuppliedResolveOption(): void
    {
        $seen = [];
        $guard = $this->guard(
            static function (string $method, string $url, array $options) use (&$seen): MockResponse {
                $seen = $options;

                return new MockResponse('');
            },
            static fn (): array => ['93.184.216.34'],
        );

        $guard->request('GET', 'https://pinned.example.test/', ['resolve' => ['pinned.example.test' => '10.0.0.5']]);

        $resolve = $seen['resolve'] ?? null;
        self::assertIsArray($resolve);
        self::assertSame('93.184.216.34', $resolve['pinned.example.test'] ?? null);
    }

    public function testItRefusesANameWhenAnyAnswerIsNonPublic(): void
    {
        $guard = $this->guard(
            static fn (): MockResponse => new MockResponse(''),
            static fn (): array => ['93.184.216.34', '100.64.1.1'],
        );

        $this->expectException(TransportException::class);

        $guard->request('GET', 'https://mixed.example.test/');
    }

    /**
     * @param Closure(string, string, array<string, mixed>): MockResponse $respond
     * @param (Closure(string): (list<string>|false))|null                $resolver
     */
    private function guard(Closure $respond, ?Closure $resolver = null): SsrfGuardedHttpClient
    {
        return new SsrfGuardedHttpClient(new MockHttpClient($respond), new NullLogger(), [], $resolver);
    }
}
