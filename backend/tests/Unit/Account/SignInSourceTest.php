<?php

declare(strict_types=1);

namespace App\Tests\Unit\Account;

use App\Account\Domain\SignInSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SignInSource::class)]
final class SignInSourceTest extends TestCase
{
    public function testAnIpv4AddressIsItsOwnSource(): void
    {
        self::assertSame(SignInSource::fromAddress('203.0.113.5')->key(), SignInSource::fromAddress('203.0.113.5')->key());
        self::assertNotSame(SignInSource::fromAddress('203.0.113.5')->key(), SignInSource::fromAddress('203.0.113.6')->key());
    }

    public function testTheKeyIsADigestOfFixedLengthNotTheAddress(): void
    {
        $key = SignInSource::fromAddress('203.0.113.5')->key();

        self::assertSame(64, \strlen($key));
        self::assertStringNotContainsString('203.0.113.5', $key);
    }

    public function testAddressesOfOneIpv6SlashSixtyFourAreOneSource(): void
    {
        self::assertSame(
            SignInSource::fromAddress('2001:db8:1:2::1')->key(),
            SignInSource::fromAddress('2001:db8:1:2:ffff:ffff:ffff:ffff')->key(),
        );
        self::assertNotSame(
            SignInSource::fromAddress('2001:db8:1:2::1')->key(),
            SignInSource::fromAddress('2001:db8:1:3::1')->key(),
        );
    }

    public function testAnIpv4MappedIpv6AddressIsTheIpv4Address(): void
    {
        self::assertSame(
            SignInSource::fromAddress('203.0.113.5')->key(),
            SignInSource::fromAddress('::ffff:203.0.113.5')->key(),
        );
    }

    public function testDifferentSpellingsOfOneIpv6AddressAreOneSource(): void
    {
        self::assertSame(
            SignInSource::fromAddress('2001:db8::1')->key(),
            SignInSource::fromAddress('2001:0db8:0000:0000:0000:0000:0000:0001')->key(),
        );
    }

    #[DataProvider('unusable')]
    public function testAnAddressThatIsMissingOrNotAnAddressIsOneSharedSource(?string $address): void
    {
        self::assertSame(SignInSource::fromAddress(null)->key(), SignInSource::fromAddress($address)->key());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function unusable(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'garbage' => ['not an address'];
    }
}
