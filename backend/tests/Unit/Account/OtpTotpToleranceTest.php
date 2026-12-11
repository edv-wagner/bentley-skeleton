<?php

declare(strict_types=1);

namespace App\Tests\Unit\Account;

use App\Account\Infrastructure\Security\OtpTotp;
use DateTimeImmutable;
use OTPHP\TOTP as AuthenticatorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A phone whose clock is up to one 30-second step out still works, and two steps out does not
 * (ADR-0050).
 *
 * The verifier used to tolerate one SECOND either side (the library's leeway is in seconds), so a
 * code the phone showed a moment before the server's step rolled over was refused. Replay
 * protection (ADR-0049) is what makes the wider window safe: whichever of the three steps a code
 * belongs to, it is accepted once.
 */
#[CoversClass(OtpTotp::class)]
final class OtpTotpToleranceTest extends TestCase
{
    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** Middle of a step, so "one step away" is unambiguous and not a boundary case. */
    private const int NOW = 1_800_000_015;

    public function testACodeFromThePreviousStepIsAccepted(): void
    {
        $step = $this->verifier()->verify(self::SECRET, $this->codeAt(self::NOW - 30));

        self::assertSame(intdiv(self::NOW - 30, 30), $step, 'the previous step is within tolerance and is reported as that step');
    }

    public function testACodeFromTheNextStepIsAccepted(): void
    {
        $step = $this->verifier()->verify(self::SECRET, $this->codeAt(self::NOW + 30));

        self::assertSame(intdiv(self::NOW + 30, 30), $step);
    }

    public function testACodeFromTheCurrentStepIsAcceptedAndReportsThisStep(): void
    {
        $step = $this->verifier()->verify(self::SECRET, $this->codeAt(self::NOW));

        self::assertSame(intdiv(self::NOW, 30), $step);
    }

    public function testACodeTwoStepsAwayIsRefused(): void
    {
        self::assertNull($this->verifier()->verify(self::SECRET, $this->codeAt(self::NOW - 60)), 'two steps behind');
        self::assertNull($this->verifier()->verify(self::SECRET, $this->codeAt(self::NOW + 60)), 'two steps ahead');
    }

    public function testAWrongCodeIsRefused(): void
    {
        $right = $this->codeAt(self::NOW);
        $wrong = str_pad((string) (((int) $right + 1) % 1_000_000), 6, '0', \STR_PAD_LEFT);

        self::assertNull($this->verifier()->verify(self::SECRET, $wrong));
    }

    private function verifier(): OtpTotp
    {
        return new OtpTotp('phpunit', new MockClock(new DateTimeImmutable('@'.self::NOW)));
    }

    private function codeAt(int $timestamp): string
    {
        return AuthenticatorCode::createFromSecret(self::SECRET)->at(max(0, $timestamp));
    }
}
