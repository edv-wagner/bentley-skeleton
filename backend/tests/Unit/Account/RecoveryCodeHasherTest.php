<?php

declare(strict_types=1);

namespace App\Tests\Unit\Account;

use App\Account\Application\RecoveryCodeHasher;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecoveryCodeHasher::class)]
final class RecoveryCodeHasherTest extends TestCase
{
    private const string KEY = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    /**
     * Pins the construction. A stored keyed hash is only found again by recomputing it exactly,
     * so a change to the context string or the derivation would silently lock every owner out of
     * their codes; this makes that a red test instead.
     */
    public function testTheKeyedHashIsHmacUnderAHkdfDerivedKey(): void
    {
        $key = base64_decode(self::KEY, true);
        self::assertIsString($key);
        $derived = hash_hkdf('sha256', $key, 32, 'bentley/mfa-recovery-code/v1');

        self::assertSame(hash_hmac('sha256', '4815162342', $derived), (new RecoveryCodeHasher(self::KEY))->keyed('4815162342'));
    }

    public function testTheHashDependsOnTheKey(): void
    {
        $other = base64_encode(str_repeat("\x01", 32));

        self::assertNotSame(
            (new RecoveryCodeHasher(self::KEY))->keyed('4815162342'),
            (new RecoveryCodeHasher($other))->keyed('4815162342'),
        );
    }

    public function testTheKeyedHashIsNotThePlainSha256(): void
    {
        $hasher = new RecoveryCodeHasher(self::KEY);

        self::assertNotSame($hasher->legacy('4815162342'), $hasher->keyed('4815162342'));
        self::assertSame(hash('sha256', '4815162342'), $hasher->legacy('4815162342'));
    }

    public function testItRefusesAKeyThatIsNotBase64(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecoveryCodeHasher('not base64 !!');
    }
}
