<?php

declare(strict_types=1);

namespace App\Platform\Infrastructure\Http;

/**
 * Decides whether an IP address is one an outbound request may connect to.
 *
 * PHP's own FILTER_FLAG_NO_PRIV_RANGE and FILTER_FLAG_NO_RES_RANGE cover RFC 1918, loopback,
 * link-local and a few reserved blocks, and nothing else: shared address space (100.64.0.0/10,
 * where carrier-grade NAT and some cloud metadata services live), the documentation ranges,
 * 192.0.0.0/24, benchmarking, multicast, and every IPv6 transition prefix (NAT64, 6to4, Teredo)
 * all pass it. So this list follows the IANA special-purpose address registries instead
 * (RFC 6890 and its updates), and is deliberately conservative: where a block contains a few
 * globally reachable addresses (192.0.0.9, 2001:1::1), the whole block is refused, because no
 * legitimate egress target lives there and "refuse" is the safe side of a mistake.
 *
 * An IPv4-mapped IPv6 address (::ffff:a.b.c.d) is judged by the IPv4 address inside it, since
 * that is where a dual-stack socket connects.
 */
final class PublicAddressFilter
{
    /** @var list<array{string, int}> */
    private const array IPV4_BLOCKED = [
        ['0.0.0.0', 8],         // "this network"
        ['10.0.0.0', 8],        // private use
        ['100.64.0.0', 10],     // shared address space (CGNAT)
        ['127.0.0.0', 8],       // loopback
        ['169.254.0.0', 16],    // link-local, including the cloud metadata address
        ['172.16.0.0', 12],     // private use
        ['192.0.0.0', 24],      // IETF protocol assignments
        ['192.0.2.0', 24],      // documentation (TEST-NET-1)
        ['192.88.99.0', 24],    // deprecated 6to4 relay anycast
        ['192.168.0.0', 16],    // private use
        ['198.18.0.0', 15],     // benchmarking
        ['198.51.100.0', 24],   // documentation (TEST-NET-2)
        ['203.0.113.0', 24],    // documentation (TEST-NET-3)
        ['224.0.0.0', 4],       // multicast
        ['240.0.0.0', 4],       // reserved, including the limited broadcast address
    ];

    /** @var list<array{string, int}> */
    private const array IPV6_BLOCKED = [
        ['::', 96],             // unspecified, loopback and deprecated IPv4-compatible
        ['64:ff9b::', 96],      // NAT64 well-known prefix: translates to any IPv4 address
        ['64:ff9b:1::', 48],    // local-use NAT64
        ['100::', 64],          // discard-only
        ['2001::', 23],         // IETF protocol assignments, including Teredo
        ['2001:db8::', 32],     // documentation
        ['2002::', 16],         // 6to4: embeds an arbitrary IPv4 address
        ['3fff::', 20],         // documentation
        ['5f00::', 16],         // segment routing SIDs
        ['fc00::', 7],          // unique local
        ['fe80::', 10],         // link-local
        ['fec0::', 10],         // deprecated site-local
        ['ff00::', 8],          // multicast
    ];

    public function isPublic(string $address): bool
    {
        $packed = inet_pton($address);

        if (false === $packed) {
            return false;
        }

        if (4 === \strlen($packed)) {
            return !$this->inAny($packed, self::IPV4_BLOCKED);
        }

        // ::ffff:0:0/96, the IPv4-mapped block.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return !$this->inAny(substr($packed, 12), self::IPV4_BLOCKED);
        }

        return !$this->inAny($packed, self::IPV6_BLOCKED);
    }

    /**
     * @param list<array{string, int}> $blocks
     */
    private function inAny(string $packed, array $blocks): bool
    {
        foreach ($blocks as [$network, $bits]) {
            $base = inet_pton($network);

            if (false !== $base && $this->inBlock($packed, $base, $bits)) {
                return true;
            }
        }

        return false;
    }

    private function inBlock(string $packed, string $base, int $bits): bool
    {
        $whole = intdiv($bits, 8);

        if (substr($packed, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }

        $remainder = $bits % 8;

        if (0 === $remainder) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (\ord($packed[$whole]) & $mask) === (\ord($base[$whole]) & $mask);
    }
}
