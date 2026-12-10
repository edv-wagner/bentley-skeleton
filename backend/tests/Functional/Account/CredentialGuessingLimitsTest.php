<?php

declare(strict_types=1);

namespace App\Tests\Functional\Account;

use App\Api\Account\LoginController;
use App\Api\Account\UseTwoFactorRecoveryController;
use App\Api\Account\VerifyTwoFactorController;
use App\Api\Attribute\RateLimit;
use App\Api\Audit\EraseMyAccountController;
use App\Api\Audit\ExportMyDataController;
use App\Api\Listener\RateLimitSubscriber;
use App\Api\Security\AuthenticatedUser;
use App\Api\Security\RateLimiterRegistry;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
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
 * (spraying many usernames from one host) and a username bucket that one address cannot fill
 * alone (many addresses against one account). The second-factor limits are per account AND
 * address, plus an hourly ceiling per account that no single address can fill alone.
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
            if ($this->refused(LoginController::class, $address, ['username' => $this->username('spray-'.$i)])) {
                break;
            }
            ++$accepted;
        }

        self::assertSame(30, $accepted, 'one address may try 30 logins in a window, however many usernames it spreads them over');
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

    // ------------------------------------------------------------------ helpers

    /**
     * Whether the subscriber turns the request away, as it would before the controller runs.
     *
     * @param class-string         $controller
     * @param array<string, mixed> $body
     */
    private function refused(string $controller, string $address, array $body = []): bool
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
            return false;
        }

        $response = $replacement();
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(429, $response->getStatusCode());
        self::assertTrue($response->headers->has('Retry-After'));

        return true;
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
