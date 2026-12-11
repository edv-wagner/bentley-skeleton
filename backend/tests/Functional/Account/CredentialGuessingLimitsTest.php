<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Account\Domain\AccountException;
use App\Api\Account\DisableTwoFactorController;
use App\Api\Account\LoginController;
use App\Api\Account\UseTwoFactorRecoveryController;
use App\Api\Account\VerifyTwoFactorController;
use App\Api\Attribute\RateLimit;
use App\Api\Audit\EraseMyAccountController;
use App\Api\Audit\ExportMyDataController;
use App\Api\Listener\ProblemJsonExceptionListener;
use App\Api\Listener\RateLimitSubscriber;
use App\Api\Security\AuthenticatedUser;
use App\Api\Security\RateLimiterRegistry;
use DateTimeImmutable;
use Psr\Log\NullLogger;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Uid\Uuid;

/**
 * What the limits on credential guessing count, and so who they stop (ADR-0050).
 *
 * `.env.test` switches rate limiting off so that the auth-flow tests can repeat logins, so these
 * tests build the subscriber with limiting ON and hand it the real controllers' own `#[RateLimit]`
 * attributes, over the real limiter factories. What is asserted is therefore what the attributes
 * and `rate_limiter.yaml` say today, not a copy of it.
 *
 * Every test uses addresses, usernames and accounts of its own: the limiter storage is shared
 * between tests, and a bucket another test has filled must not be able to refuse this one.
 *
 * The recurring question is "can one party use up the budget of another?". The three limits on a
 * login are an address+username bucket (a guesser exhausts only their own), an address bucket
 * that counts only FAILED sign-ins (spraying many usernames from one host, without throttling the
 * people who sign in correctly behind the same address) and a username bucket that one address
 * cannot fill alone (many addresses against one account). The second-factor limits are per account
 * AND address, plus an hourly ceiling per account that no single address can fill alone.
 *
 * A failed sign-in is one the API answers with 401: that is what the subscriber sees, and what
 * `ProblemJsonExceptionListener` makes of "invalid credentials".
 */
final class CredentialGuessingLimitsTest extends KernelTestCase
{
    private RateLimitSubscriber $limits;
    private TokenStorageInterface $tokens;
    private int $addresses = 0;
    private string $namespace;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->tokens = $container->get('security.token_storage');
        $this->limits = new RateLimitSubscriber($container->get(RateLimiterRegistry::class), $this->tokens, true);
        $this->namespace = bin2hex(random_bytes(4));
    }

    // ------------------------------------------------------------------ login

    public function testOneAddressCannotSprayPasswordsAcrossManyUsernames(): void
    {
        $address = $this->address();
        $accepted = 0;

        for ($i = 0; $i < 40; ++$i) {
            if ($this->failedLogin($address, $this->username('spray-'.$i))) {
                break;
            }
            ++$accepted;
        }

        self::assertSame(30, $accepted, 'one address may fail 30 sign-ins in a window, however many usernames it spreads them over');
    }

    public function testManySuccessfulSignInsFromOneAddressAreNotCounted(): void
    {
        // A shift starts: a warehouse full of people behind one NAT address sign in within minutes.
        $address = $this->address();

        for ($i = 0; $i < 60; ++$i) {
            self::assertFalse(
                $this->login($address, $this->username('shift-'.$i), Response::HTTP_OK),
                'sign-in '.$i.' succeeds and must not use up the address\'s budget against spraying',
            );
        }
    }

    public function testASignInThatStopsAtTheSecondFactorIsNotCounted(): void
    {
        // A correct password answered with the MFA challenge is a 200 like any other success.
        $address = $this->address();

        for ($i = 0; $i < 40; ++$i) {
            self::assertFalse($this->login($address, $this->username('mfa-'.$i), Response::HTTP_OK));
        }

        self::assertFalse($this->failedLogin($address, $this->username('mfa-after')), 'the address still has its whole failure budget');
    }

    public function testThirtyFailuresRefuseTheNextSignInEvenWithTheCorrectPassword(): void
    {
        $address = $this->address();

        for ($i = 0; $i < 30; ++$i) {
            self::assertFalse($this->failedLogin($address, $this->username('fail-'.$i)), 'failure '.$i);
        }

        // The refusal comes before the password is looked at, so a correct one gets no further than a wrong one.
        self::assertTrue(
            $this->login($address, $this->username('colleague'), Response::HTTP_OK),
            'the 31st request is refused, however it would have ended',
        );
        self::assertFalse(
            $this->login($this->address(), $this->username('elsewhere'), Response::HTTP_OK),
            'another address is not affected',
        );
    }

    public function testASuccessBetweenFailuresNeitherUsesUpNorRestoresTheFailureBudget(): void
    {
        $address = $this->address();

        // Failures and successes alternate: only the failures count, the successes do not.
        for ($i = 0; $i < 29; ++$i) {
            self::assertFalse($this->failedLogin($address, $this->username('alt-f-'.$i)), 'failure '.$i);
            self::assertFalse($this->login($address, $this->username('alt-s-'.$i), Response::HTTP_OK), 'success '.$i);
        }

        // Twenty-nine successes have not used up the thirtieth failure ...
        self::assertFalse($this->failedLogin($address, $this->username('alt-f-last')), 'the 30th failure still fits');

        // ... and have not restored anything either: an attacker who holds one valid account must not
        // be able to spray indefinitely by signing in to it between rounds.
        self::assertTrue($this->login($address, $this->username('alt-s-last'), Response::HTTP_OK), 'the budget of failures is spent');
    }

    public function testARefusalBecauseTheAccountIsLockedIsNotAGuess(): void
    {
        // No password is checked when a lock refuses, so nothing was guessed. Counting it would make
        // everyone behind an address pay for one person who keeps retrying a locked account.
        $address = $this->address();

        for ($i = 0; $i < 40; ++$i) {
            self::assertFalse(
                $this->login($address, $this->username('locked-'.$i), Response::HTTP_UNPROCESSABLE_ENTITY),
                'locked refusal '.$i,
            );
        }
    }

    public function testOnlyInvalidCredentialsAreAnsweredWithTheStatusThatCounts(): void
    {
        $listener = new ProblemJsonExceptionListener(new NullLogger());
        $answer = static function (AccountException $exception) use ($listener): int {
            $event = new ExceptionEvent(
                self::$kernel ?? self::bootKernel(),
                Request::create('/api/v1/auth/login', 'POST'),
                HttpKernelInterface::MAIN_REQUEST,
                $exception,
            );
            $listener($event);

            $response = $event->getResponse();
            self::assertInstanceOf(Response::class, $response);

            return $response->getStatusCode();
        };

        self::assertSame(Response::HTTP_UNAUTHORIZED, $answer(AccountException::invalidCredentials()), 'a wrong password or username counts');
        self::assertNotSame(Response::HTTP_UNAUTHORIZED, $answer(AccountException::accountLocked(new DateTimeImmutable('+1 hour'))), 'a lock refusal does not');
        self::assertNotSame(Response::HTTP_UNAUTHORIZED, $answer(AccountException::accountNotActive()), 'a correct password on an account that may not sign in does not');
    }

    public function testManyAddressesCannotGuessOneUsernameWithoutEnd(): void
    {
        $username = $this->username('target');
        $accepted = 0;

        for ($i = 0; $i < 250; ++$i) {
            if ($this->refused(LoginController::class, $this->address(), ['username' => $username])) {
                break;
            }
            ++$accepted;
        }

        self::assertSame(200, $accepted, 'one username may be tried 200 times in an hour, from however many addresses');
    }

    public function testTheSameUsernameInAnyCaseIsOneBucket(): void
    {
        $accepted = 0;
        $name = $this->username('Mixed');

        for ($i = 0; $i < 250; ++$i) {
            $spelling = 0 === $i % 2 ? strtoupper($name) : strtolower($name);

            if ($this->refused(LoginController::class, $this->address(), ['username' => ' '.$spelling.' '])) {
                break;
            }
            ++$accepted;
        }

        self::assertSame(200, $accepted, 'capitalisation and surrounding spaces must not give a username a second budget');
    }

    public function testOneAddressFailingOnAnAccountDoesNotUseUpTheBudgetOfAnotherAddress(): void
    {
        $username = $this->username('shared');
        $attacker = $this->address();

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->refused(LoginController::class, $attacker, ['username' => $username]));
        }
        self::assertTrue($this->refused(LoginController::class, $attacker, ['username' => $username]), 'the sixth try from one address is refused');

        self::assertFalse(
            $this->refused(LoginController::class, $this->address(), ['username' => $username]),
            'the owner, from another address, still has a budget',
        );
    }

    // ------------------------------------------------------------------ second factor

    public function testAnAttackerWhoUsesUpTheirTotpBudgetDoesNotUseUpTheOwners(): void
    {
        $account = Uuid::v7();
        $attacker = $this->address();
        $this->signInAs($account);

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->refused(VerifyTwoFactorController::class, $attacker));
        }
        self::assertTrue($this->refused(VerifyTwoFactorController::class, $attacker), 'the attacker is refused after five codes');

        self::assertFalse(
            $this->refused(VerifyTwoFactorController::class, $this->address()),
            'the owner, from another address, is not refused because someone else used up the budget',
        );
    }

    public function testAnAttackerWhoUsesUpTheirRecoveryBudgetDoesNotUseUpTheOwners(): void
    {
        $account = Uuid::v7();
        $attacker = $this->address();
        $this->signInAs($account);

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->refused(UseTwoFactorRecoveryController::class, $attacker));
        }
        self::assertTrue($this->refused(UseTwoFactorRecoveryController::class, $attacker));

        self::assertFalse($this->refused(UseTwoFactorRecoveryController::class, $this->address()));
    }

    public function testCodesGuessedFromManyAddressesAreBoundedPerAccount(): void
    {
        $this->signInAs(Uuid::v7());
        $accepted = 0;

        for ($i = 0; $i < 70; ++$i) {
            // Five from each address: none of them runs into its own limit first.
            if ($this->refused(VerifyTwoFactorController::class, $this->addressNumber(intdiv($i, 5)))) {
                break;
            }
            ++$accepted;
        }

        self::assertSame(50, $accepted, 'an account takes 50 code attempts an hour from all addresses together');
    }

    public function testTheHourlyBudgetOfAnAccountIsSharedByTotpAndRecoveryCodes(): void
    {
        $this->signInAs(Uuid::v7());

        for ($i = 0; $i < 50; ++$i) {
            self::assertFalse($this->refused(VerifyTwoFactorController::class, $this->addressNumber(intdiv($i, 5))), 'attempt '.$i);
        }

        self::assertTrue(
            $this->refused(UseTwoFactorRecoveryController::class, $this->address()),
            'recovery codes are guessed against the same account: they do not get a budget of their own',
        );
    }

    // ------------------------------------------------------------------ personal data

    public function testTheExportOfPersonalDataIsLimited(): void
    {
        $this->signInAs(Uuid::v7());
        $address = $this->address();

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->refused(ExportMyDataController::class, $address), 'export '.$i);
        }

        self::assertTrue($this->refused(ExportMyDataController::class, $address), 'a sixth export in the hour is refused');
    }

    public function testTheExportLimitIsPerUser(): void
    {
        $this->signInAs(Uuid::v7());
        $address = $this->address();

        for ($i = 0; $i < 6; ++$i) {
            $this->refused(ExportMyDataController::class, $address);
        }

        $this->signInAs(Uuid::v7());
        self::assertFalse($this->refused(ExportMyDataController::class, $address), 'another user behind the same address has a budget of their own');
    }

    public function testSelfErasureIsLimited(): void
    {
        $this->signInAs(Uuid::v7());
        $address = $this->address();

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->refused(EraseMyAccountController::class, $address), 'erase '.$i);
        }

        self::assertTrue($this->refused(EraseMyAccountController::class, $address), 'a sixth erasure request in the hour is refused');
    }

    /**
     * Removing the second factor and erasing the account ask for the password and a code
     * (ADR-0052), so they are a place to guess both. What limits the guessing is that the budget
     * is charged for every request, and a request the controller answers with a refusal still
     * costs one.
     */
    public function testRefusedReauthenticationAttemptsStillSpendTheBudget(): void
    {
        $this->signInAs(Uuid::v7());
        $address = $this->address();

        for ($i = 0; $i < 10; ++$i) {
            self::assertFalse($this->refused(DisableTwoFactorController::class, $address, answered: Response::HTTP_FORBIDDEN), 'disable '.$i);
        }

        self::assertTrue($this->refused(DisableTwoFactorController::class, $address, answered: Response::HTTP_FORBIDDEN), 'an eleventh attempt in the hour is refused');
    }

    public function testRefusedErasureAttemptsStillSpendTheBudget(): void
    {
        $this->signInAs(Uuid::v7());
        $address = $this->address();

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($this->refused(EraseMyAccountController::class, $address, answered: Response::HTTP_FORBIDDEN), 'erase '.$i);
        }

        self::assertTrue($this->refused(EraseMyAccountController::class, $address, answered: Response::HTTP_FORBIDDEN), 'a sixth attempt in the hour is refused');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Whether the subscriber turns the request away, as it would before the controller runs.
     *
     * @param class-string         $controller
     * @param array<string, mixed> $body
     * @param int                  $answered   the status the controller ends up with, when it is not turned away
     */
    private function refused(string $controller, string $address, array $body = [], int $answered = Response::HTTP_OK): bool
    {
        $request = Request::create(
            '/probe',
            'POST',
            server: ['REMOTE_ADDR' => $address, 'CONTENT_TYPE' => 'application/json'],
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );

        // The controller's own `#[RateLimit]` attributes, read off its class as the kernel does.
        $attributes = array_map(
            static fn (ReflectionAttribute $attribute): object => $attribute->newInstance(),
            (new ReflectionClass($controller))->getAttributes(RateLimit::class),
        );
        $untouched = static fn (): Response => new Response();
        $event = new ControllerEvent(self::$kernel ?? self::bootKernel(), $untouched, $request, HttpKernelInterface::MAIN_REQUEST);
        $event->setController($untouched, [RateLimit::class => $attributes]);

        ($this->limits)($event);

        // The controller is replaced by a closure that answers 429 only when the request is refused.
        $replacement = $event->getController();

        if ($replacement === $untouched) {
            // Not turned away: the controller runs, and its answer reaches the subscriber's response hook.
            $this->limits->onResponse(new ResponseEvent(
                self::$kernel ?? self::bootKernel(),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                new Response('', $answered),
            ));

            return false;
        }

        $response = $replacement();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(429, $response->getStatusCode());
        self::assertTrue($response->headers->has('Retry-After'));

        return true;
    }

    /** A sign-in of `$username` from `$address` that ends with `$answered`; whether it was turned away first. */
    private function login(string $address, string $username, int $answered): bool
    {
        return $this->refused(LoginController::class, $address, ['username' => $username], $answered);
    }

    /** A sign-in with a wrong password or an unknown username: the API answers 401. */
    private function failedLogin(string $address, string $username): bool
    {
        return $this->login($address, $username, Response::HTTP_UNAUTHORIZED);
    }

    private function signInAs(Uuid $account): void
    {
        $user = new AuthenticatedUser($account, 'probe', [], 1, [], 'pending');
        $this->tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function username(string $label): string
    {
        return $label.'-'.$this->namespace;
    }

    /** An address no other test (and no earlier run) uses. */
    private function address(): string
    {
        return $this->addressNumber(++$this->addresses + 10_000);
    }

    private function addressNumber(int $number): string
    {
        // 10.x.y.z derived from a per-test namespace and a counter: distinct per test and per run.
        $base = hexdec(substr($this->namespace, 0, 4)) % 200;

        return \sprintf('10.%d.%d.%d', $base + 1, intdiv($number, 250) % 250, $number % 250 + 1);
    }
}
