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

    // ------------------------------------------------------------------ a refusal is on the record

    public function testAWrongPasswordBeforeDisablingTheFactorLeavesAnEventNamingTheUser(): void
    {
        $user = $this->createUser('audit-disable-password');
        $secret = $this->enrol($user);
        $this->nextTimeStep();

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => 'a-guess-at-the-password', 'code' => $this->totpCode($secret)], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        $events = $this->failureEventsOf($user);
        self::assertCount(1, $events, 'The refusal rolls back its own transaction; the event must not go with it.');
        self::assertSame(['failed' => 'password', 'purpose' => 'disable_mfa'], $events[0]['payload']);
        self::assertTrue($this->reload($user)->hasEnrolledTotp());
    }

    public function testAWrongCodeAfterTheRightPasswordIsRecordedAsTheCodeThatFailed(): void
    {
        $user = $this->createUser('audit-disable-code');
        $secret = $this->enrol($user);
        $this->nextTimeStep();
        $right = $this->totpCode($secret);
        $wrong = '000000' === $right ? '000001' : '000000';

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => self::PASSWORD, 'code' => $wrong], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        $events = $this->failureEventsOf($user);
        self::assertCount(1, $events);
        self::assertSame(['failed' => 'code', 'purpose' => 'disable_mfa'], $events[0]['payload'], 'A wrong code means the password was right, which is worth telling apart.');
    }

    public function testAWrongPasswordBeforeErasingTheAccountLeavesAnEventNamingTheUser(): void
    {
        $user = $this->createUser('audit-erase');
        $this->logIn($user);

        $this->json('DELETE', '/api/v1/me', ['password' => 'a-guess-at-the-password'], $this->csrfHeader());

        self::assertResponseStatusCodeSame(403);
        $events = $this->failureEventsOf($user);
        self::assertCount(1, $events);
        self::assertSame(['failed' => 'password', 'purpose' => 'erase_account'], $events[0]['payload']);
        self::assertSame(UserStatus::Active, $this->reload($user)->status());
    }

    public function testNeitherTheSubmittedPasswordNorTheCodeIsEverStored(): void
    {
        $user = $this->createUser('audit-no-secrets');
        $this->enrol($user);

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => 'secret-guess-3b7f1d', 'code' => '918273'], $this->csrfHeader());
        self::assertResponseStatusCodeSame(403);

        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT * FROM security_event WHERE actor_id = :id', ['id' => $user->id()->toRfc4122()]);
        self::assertNotEmpty($this->failureEventsOf($user));
        self::assertStringNotContainsString('secret-guess-3b7f1d', json_encode($rows, \JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('918273', json_encode($rows, \JSON_THROW_ON_ERROR));
    }

    public function testASuccessfulReauthenticationRecordsNoFailure(): void
    {
        $user = $this->createUser('audit-success');
        $secret = $this->enrol($user);
        $this->nextTimeStep();

        $this->json('DELETE', '/api/v1/account/mfa', ['password' => self::PASSWORD, 'code' => $this->totpCode($secret)], $this->csrfHeader());

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->failureEventsOf($user));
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

    /**
     * @return list<array{actor: string, payload: array<string, mixed>}>
     */
    private function failureEventsOf(User $user): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT actor_id, payload FROM security_event WHERE type = 'reauthentication_failed' AND actor_id = :id ORDER BY id",
            ['id' => $user->id()->toRfc4122()],
        );

        $events = [];
        foreach ($rows as $row) {
            self::assertIsString($row['actor_id']);
            self::assertIsString($row['payload']);
            $payload = json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            /** @var array<string, mixed> $payload */
            $events[] = ['actor' => $row['actor_id'], 'payload' => $payload];
        }

        return $events;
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
