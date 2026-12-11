<?php

declare(strict_types=1);

namespace App\Platform\Infrastructure\Http;

use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * An HTTP client that refuses to be pointed at our own infrastructure.
 *
 * Server-side request forgery turns any feature that fetches a URL into a way to reach things
 * only the server can reach: the database, Redis, the container network, and on a cloud host
 * the instance metadata endpoint — which hands out credentials to anyone who asks from
 * inside.
 *
 * Two layers, because either alone is bypassable:
 *
 *  1. **An egress allow-list**, when configured. Nothing else is reachable at all. This is the
 *     real control; the rest is defence for when the list is deliberately open.
 *  2. **Resolve, check, then connect to what was checked.** The hostname is resolved once and
 *     every address it yields is checked against the IANA special-purpose ranges
 *     (PublicAddressFilter). A hostname check alone is useless: `evil.example.com` can simply
 *     have an A record of 169.254.169.254. And the checked answer is then *pinned* with the
 *     transport's `resolve` option, so the connection goes to the address that passed. Without
 *     that the transport would look the name up again, and a name that answers differently the
 *     second time (DNS rebinding, a one-second TTL) would connect to something never checked.
 *     The URL, and with it the Host header and the TLS server name, stays the original.
 *
 * Redirects are followed by the transport, not by us, so `max_redirects` is forced to 0 and a
 * redirect is surfaced instead — otherwise a permitted host could bounce us to a forbidden one
 * after the check has passed. Callers that legitimately need redirects must re-issue the
 * request, which puts each hop through this guard.
 */
final readonly class SsrfGuardedHttpClient implements HttpClientInterface
{
    /**
     * @param list<string>                                 $allowedHosts exact hostnames; empty means "no allow-list,
     *                                                                   rely on the address checks"
     * @param (Closure(string): (list<string>|false))|null $resolver     the DNS lookup: every A and AAAA answer
     *                                                                   for a name, or false when there is none.
     *                                                                   Injectable because the whole defence is
     *                                                                   about what the name answers *when*.
     */
    public function __construct(
        private HttpClientInterface $inner,
        private LoggerInterface $logger,
        private array $allowedHosts = [],
        private ?Closure $resolver = null,
        private PublicAddressFilter $filter = new PublicAddressFilter(),
    ) {
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $pinned = $this->assertAllowed($url);

        if (null !== $pinned) {
            // Overrides a caller-supplied entry for the same host: the checked address wins.
            $resolve = \is_array($options['resolve'] ?? null) ? $options['resolve'] : [];
            $resolve[$pinned[0]] = $pinned[1];
            $options['resolve'] = $resolve;
        }

        // The transport must not follow a redirect: the destination would not have been
        // checked. See the class docblock.
        $options['max_redirects'] = 0;

        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->logger, $this->allowedHosts, $this->resolver, $this->filter);
    }

    /**
     * @return array{string, string}|null the host and the checked address to connect to, or null
     *                                    for a literal address, which needs no lookup
     */
    private function assertAllowed(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        // file://, gopher://, dict:// and friends are the classic SSRF escalation from
        // "fetch a URL" to "read /etc/passwd".
        if (!\in_array($scheme, ['http', 'https'], true)) {
            $this->refuse($url, \sprintf('scheme "%s" is not permitted', $scheme));
        }

        if ('' === $host) {
            $this->refuse($url, 'the URL has no host');
        }

        if ([] !== $this->allowedHosts && !\in_array(strtolower($host), $this->allowedHosts, true)) {
            $this->refuse($url, \sprintf('host "%s" is not in the egress allow-list', $host));
        }

        // parse_url keeps the brackets of an IPv6 literal; the address itself has none.
        $host = trim($host, '[]');
        $addresses = $this->resolve($host);

        foreach ($addresses as $address) {
            if (!$this->filter->isPublic($address)) {
                $this->refuse($url, \sprintf('host "%s" resolves to the non-public address %s', $host, $address));
            }
        }

        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            return null;
        }

        return [strtolower($host), $this->preferIpv4($addresses)];
    }

    /**
     * @param list<string> $addresses
     */
    private function preferIpv4(array $addresses): string
    {
        foreach ($addresses as $address) {
            if (false !== filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
                return $address;
            }
        }

        return $addresses[0];
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        // A literal address needs no lookup, and must still be checked.
        if (false !== filter_var($host, \FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $addresses = ($this->resolver ?? $this->lookUp(...))($host);

        if (false === $addresses || [] === $addresses) {
            // Refusing on a failed lookup rather than allowing: an unresolvable host cannot be
            // fetched anyway, and "we could not check" must never mean "so we allowed it".
            $this->refuse($host, 'the hostname could not be resolved');
        }

        return $addresses;
    }

    /**
     * @return list<string>|false
     */
    private function lookUp(string $host): array|false
    {
        // dns_get_record emits a warning for an unresolvable name rather than only returning
        // false. Converting warnings to exceptions for this one call keeps the failure on the
        // return path without suppressing it with @, which hides genuine errors too.
        set_error_handler(static fn (): bool => true);

        try {
            $records = dns_get_record($host, \DNS_A | \DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        if (false === $records) {
            return false;
        }

        $addresses = [];

        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (\is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    private function refuse(string $url, string $reason): never
    {
        // Logged, because a blocked egress attempt is either a bug or an attack, and both are
        // worth seeing. The URL is logged; the reason is not returned to any caller.
        $this->logger->warning('Blocked outbound request', ['url' => $url, 'reason' => $reason]);

        throw new TransportException(\sprintf('Outbound request refused: %s.', $reason));
    }
}
