<?php

declare(strict_types=1);

namespace App\Account\Domain;

use DateTimeImmutable;
use Symfony\Component\Uid\Uuid;

interface MfaRecoveryCodeRepository
{
    public function save(MfaRecoveryCode $code): void;

    /** Remove every recovery code a user holds — on disable, reset, or re-enrollment. */
    public function deleteAllForUser(Uuid $userId): void;

    /**
     * Spend one of a user's codes, if it exists and has not been spent.
     *
     * One conditional UPDATE, scoped to the user: of any number of requests presenting the same
     * code exactly one gets `true`, and a code a reset deleted, or one that belongs to another
     * account, gets `false` like one that never existed. Scoping on the user is load-bearing: a
     * recovery code is globally unique, but the caller is identified by the challenge token's
     * `sub`, so a code that belongs to a different user must never be spendable against it.
     *
     * The only place a presented code is matched against what is stored.
     *
     * @return bool whether THIS call spent the code
     */
    public function spend(Uuid $userId, string $codeHash, DateTimeImmutable $now): bool;
}
