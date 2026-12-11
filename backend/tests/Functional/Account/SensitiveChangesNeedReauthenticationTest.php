<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\User;
use App\Account\Domain\UserStatus;
use App\Tests\Functional\ApiTestCase;
use OTPHP\TOTP;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Turning off the second factor and erasing the account are the two things a stolen session must
 * not be able to do (ADR-0052). A session is not proof that the person at the keyboard is the
 * owner, so both ask for the current password and, when a second factor is enrolled, a fresh code.
 *
 * Both used to be a bare DELETE: anyone holding the cookies could remove the factor that was
 * supposed to protect the account, or erase it, with no secret at all.
 *
 * Failed attempts are limited by the endpoints' own `#[RateLimit]`, which charges every request,
 * the failed ones included (see CredentialGuessingLimitsTest).
 */
final class SensitiveChangesNeedReauthenticationTest extends ApiTestCase
{
    use ClockSensitiveTrait;

    // ------------------------------------------------------------------ disable the second factor

    public function testDisablingTheFactorWithoutAnyCredentialIsRefused(): void
    {
        $user = $this->createUser('disable-bare');
        $this->enrol($user);

        $this->json('DELETE', '/api/v1/account/mfa', [], $this->csrfHeader());

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), 'a bare DELETE removed the second factor');
        self::assertTrue($this->reload($user)->hasEnrolledTotp());
    }

    public function testDisablingTheFactorWithAWrongPasswordIsRefused(): void
    {
        $user = $this->createUser('disable-password');
        $secret = $this->enrol($user);
        $this->nextTimeStep();

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => 'not-the-password', 'code' => $this->totpCode($secret)], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($user)->hasEnrolledTotp());
    }

    public function testDisablingTheFactorWithoutACodeIsRefused(): void
    {
        $user = $this->createUser('disable-nocode');
        $this->enrol($user);

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => self::PASSWORD], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($user)->hasEnrolledTotp());
    }

    public function testDisablingTheFactorWithAWrongCodeIsRefused(): void
    {
        $user = $this->createUser('disable-wrongcode');
        $secret = $this->enrol($user);
        $this->nextTimeStep();
        $right = $this->totpCode($secret);
        $wrong = '000000' === $right ? '000001' : '000000';

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => self::PASSWORD, 'code' => $wrong], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($user)->hasEnrolledTotp());
    }

    public function testACodeThatWasAlreadyAcceptedCannotConfirmDisabling(): void
    {
        $user = $this->createUser('disable-replay');
        $secret = $this->enrol($user);

        // Enrolment spent this time step's code. The same code a second time is a replay.
        $this->json('DELETE', '/api/v1/account/mfa', ['password' => self::PASSWORD, 'code' => $this->totpCode($secret)], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reload($user)->hasEnrolledTotp());
    }

    public function testDisablingTheFactorWithThePasswordAndAFreshCodeWorks(): void
    {
        $user = $this->createUser('disable-ok');
        $secret = $this->enrol($user);
        $this->nextTimeStep();

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => self::PASSWORD, 'code' => $this->totpCode($secret)], $this->csrfHeader());

        self::assertResponseStatusCodeSame(204);
        self::assertFalse($this->reload($user)->hasEnrolledTotp());
    }

    // ------------------------------------------------------------------ erase my own account

    public function testErasingTheAccountWithoutAnyCredentialIsRefused(): void
    {
        $user = $this->createUser('erase-bare');
        $this->logIn($user);

        $this->json('DELETE', '/api/v1/me', [], $this->csrfHeader());

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode(), 'a bare DELETE erased the account');
        self::assertSame(UserStatus::Active, $this->reload($user)->status());
    }

    public function testErasingTheAccountWithAWrongPasswordIsRefused(): void
    {
        $user = $this->createUser('erase-password');
        $this->logIn($user);

        $this->json('DELETE', '/api/v1/me', ['password' => 'not-the-password'], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        self::assertSame(UserStatus::Active, $this->reload($user)->status());
    }

    public function testErasingTheAccountWithThePasswordWorksWhenNoFactorIsEnrolled(): void
    {
        $user = $this->createUser('erase-ok');
        $this->logIn($user);

        $this->json('DELETE', '/api/v1/me', ['password' => self::PASSWORD], $this->csrfHeader());

        self::assertResponseIsSuccessful();
        self::assertSame(UserStatus::Anonymised, $this->reload($user)->status());
    }

    public function testErasingAnAccountWithAFactorNeedsAFreshCodeToo(): void
    {
        $user = $this->createUser('erase-mfa');
        $secret = $this->enrol($user);
        $this->nextTimeStep();

        $this->json('DELETE', '/api/v1/me', ['password' => self::PASSWORD], $this->csrfHeader());
        self::assertResponseStatusCodeSame(403);
        self::assertSame(UserStatus::Active, $this->reload($user)->status());

        $this->json('DELETE', '/api/v1/me', ['password' => self::PASSWORD, 'code' => $this->totpCode($secret)], $this->csrfHeader());
        self::assertResponseIsSuccessful();
        self::assertSame(UserStatus::Anonymised, $this->reload($user)->status());
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Enrol and confirm a factor for the user, leaving them signed in. Returns the secret.
     */
    private function enrol(User $user): string
    {
        $this->logIn($user);

        $this->json('POST', '/api/v1/account/mfa/enrol', [], $this->csrfHeader());
        self::assertResponseIsSuccessful();
        $secret = $this->responseString('secret');

        $this->json('POST', '/api/v1/account/mfa/confirm', ['code' => $this->totpCode($secret)], $this->csrfHeader());
        self::assertResponseIsSuccessful();

        return $secret;
    }

    private function totpCode(string $secret): string
    {
        \assert('' !== $secret);

        return TOTP::createFromSecret($secret, $this->totpClock())->now();
    }

    /** A code that was accepted is never accepted again, so a second check is a step later. */
    private function nextTimeStep(): void
    {
        $this->totpClock()->sleep(30);
    }

    private function totpClock(): MockClock
    {
        if (!Clock::get() instanceof MockClock) {
            self::mockTime();
        }

        $clock = Clock::get();
        \assert($clock instanceof MockClock);

        return $clock;
    }
}
