<?php

declare(strict_types=1);

namespace App\Account\Domain;

/**
 * Where a sign-in attempt came from, as far as a lockout is concerned (ADR-0050).
 *
 * An IPv4 address is its own source. An IPv6 address is represented by its /64: that is the
 * smallest block a network is handed, so whoever holds one holds 2^64 addresses, and counting
 * each address separately would give them a new, empty count for every guess.
 *
 * Only a digest is kept, so the lockout table is not a second list of the addresses people sign
 * in from. An address that is unknown, or is not an address, is one source of its own: failing
 * to say where an attempt came from must not be a way to get a count of one's own.
 */
final readonly class SignInSource
{
    private function __construct(private string $key)
    {
    }

    public static function fromAddress(?string $address): self
    {
        return new self(hash('sha256', self::normalise($address)));
    }

    /** What the lockout table stores: 64 hex characters. */
    public function key(): string
    {
        return $this->key;
    }

    private static function normalise(?string $address): string
    {
        $binary = null === $address ? false : inet_pton($address);

        if (false === $binary) {
            return 'unknown';
        }

        if (16 === \strlen($binary)) {
            // An IPv4-mapped address (::ffff:a.b.c.d) is that IPv4 address, not a /64 of its own.
            if (str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
                return (string) inet_ntop(substr($binary, 12));
            }

            return inet_ntop(substr($binary, 0, 8).str_repeat("\0", 8)).'/64';
        }

        return (string) inet_ntop($binary);
    }
}
