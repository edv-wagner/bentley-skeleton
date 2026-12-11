<?php

declare(strict_types=1);

namespace App\Account\Domain;

/**
 * How the stored hash of a recovery code was computed (ADR-0052).
 *
 * A recovery code is ten digits, so a hash of it that depends on nothing but the code can be
 * searched exhaustively by anyone who reads the table. The scheme is stored per row because the
 * old rows cannot be rewritten: the plaintext is gone, so each one stays valid, and is looked up,
 * the way it was minted until it is used or its owner generates a new set.
 */
enum RecoveryCodeHashScheme: string
{
    /** `sha256(code)`: minted before ADR-0052. Never written for a new code. */
    case Sha256 = 'sha256';

    /** `HMAC-SHA-256(code)` under a key derived from `TOTP_SECRET_KEY`. */
    case HmacSha256 = 'hmac-sha256';
}
