<?php

declare(strict_types=1);

namespace App\Account\Application;

use App\Shared\Domain\TokenHash;
use InvalidArgumentException;

/**
 * Hashes a recovery code for storage and for lookup (ADR-0052).
 *
 * A recovery code is ten random digits: 10^10 values, which a modern GPU hashes through in
 * minutes. Whatever hash is stored must therefore depend on something a copy of the table does
 * not contain. The key is derived with HKDF from `TOTP_SECRET_KEY`, the secret that already
 * guards the second factor at rest, under a context string of its own, so no new secret has to
 * be provisioned and the TOTP encryption key itself is never used as an HMAC key.
 *
 * Not an interface: there is one implementation, and nothing to substitute in a test, because the
 * key is a plain configuration value.
 */
final readonly class RecoveryCodeHasher
{
    /** Binds the derived key to this one purpose. Changing it invalidates every stored keyed code. */
    private const string CONTEXT = 'bentley/mfa-recovery-code/v1';

    /** @var non-empty-string */
    private string $key;

    public function __construct(string $keyBase64)
    {
        $decoded = base64_decode($keyBase64, true);

        if (false === $decoded || '' === $decoded) {
            throw new InvalidArgumentException('TOTP_SECRET_KEY must be base64-encoded.');
        }

        $this->key = hash_hkdf('sha256', $decoded, 32, self::CONTEXT);
    }

    /** The hash a code minted today is stored under. */
    public function keyed(string $normalizedCode): string
    {
        return hash_hmac('sha256', $normalizedCode, $this->key);
    }

    /** The hash a code minted before ADR-0052 is stored under; only for looking those up. */
    public function legacy(string $normalizedCode): string
    {
        return TokenHash::of($normalizedCode)->value;
    }
}
