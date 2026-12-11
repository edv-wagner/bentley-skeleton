<?php

declare(strict_types=1);

namespace App\Account\Infrastructure\Security;

use App\Account\Application\Totp;
use OTPHP\TOTP as OtpTotpLib;
use Psr\Clock\ClockInterface;

/**
 * spomky-labs/otphp implementation of {@see Totp} (ADR-0026).
 *
 * HMAC-SHA1, 6 digits, 30-second period — the values every authenticator app defaults to, so
 * a Microsoft/Google Authenticator scan works with no per-app configuration. Verification
 * accepts the code of the previous, the current and the next 30-second step, so a phone whose
 * clock is up to a step out (or a code typed just as the step rolls over) works. The library's own
 * leeway is in seconds and is not used. A wider window would be unsafe on its own; it is safe here
 * because a code is accepted once, the step of the last accepted code being recorded (ADR-0049).
 *
 * The library class is aliased because PHP class names are case-insensitive: the unqualified
 * `TOTP` would collide with the {@see Totp} port imported above, which on a case-insensitive
 * filesystem is the same name.
 */
final readonly class OtpTotp implements Totp
{
    public function __construct(private string $issuer, private ClockInterface $clock)
    {
    }

    public function generateSecret(): string
    {
        return OtpTotpLib::create()->getSecret();
    }

    public function provisioningUri(string $label, string $secret): string
    {
        // otphp rejects empty strings; both values are non-empty by construction (the username is
        // a stored account identifier, the secret was just generated), so the asserts only
        // narrow the type for the library call.
        \assert('' !== $label && '' !== $secret);

        $totp = OtpTotpLib::createFromSecret($secret);
        $totp->setLabel($label);
        \assert('' !== $this->issuer);
        $totp->setIssuer($this->issuer);

        return $totp->getProvisioningUri();
    }

    public function verify(string $secret, string $code): ?int
    {
        \assert('' !== $secret && '' !== $code);

        $totp = OtpTotpLib::createFromSecret($secret, $this->clock);
        $now = $this->clock->now()->getTimestamp();

        // One step either side, spelled out so that the step the code matched is known. Each
        // comparison is constant-time inside the library.
        foreach ([-1, 0, 1] as $stepsAway) {
            $at = max(0, $now + $stepsAway * $totp->getPeriod());

            if ($totp->verify($code, $at)) {
                return intdiv($at - $totp->getEpoch(), $totp->getPeriod());
            }
        }

        return null;
    }
}
