<?php

declare(strict_types=1);

namespace App\Api\Listener;

use App\Api\Attribute\RateLimit;
use App\Api\Security\AuthenticatedUser;
use App\Api\Security\RateLimiterRegistry;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Applies the `#[RateLimit]` policy declared on a controller.
 *
 * Runs on the CONTROLLER event rather than the request event, because that is the first
 * moment the attribute is readable — and it is still before the controller executes, so a
 * limited request costs nothing beyond routing.
 *
 * Every response carries `X-RateLimit-*`, not just the rejections: a client that can see its
 * remaining budget can slow down, whereas one that only learns on a 429 has to back off
 * blindly.
 *
 * A limit declared `onlyFailures` is looked at before the controller and charged after it: the
 * request is refused up front if the budget is already spent, without consuming anything, and one
 * token is consumed only when the answer is 401 (ADR-0051). What a controller does with a request
 * that turns out well therefore costs nothing against it.
 */
#[AsEventListener(event: ControllerEvent::class, priority: -8)]
#[AsEventListener(event: ResponseEvent::class, method: 'onResponse')]
final readonly class RateLimitSubscriber
{
    private const string ATTRIBUTE = '_rate_limit_result';

    /** The limiters to charge one token if the request ends in a failure. */
    private const string PENDING_FAILURES = '_rate_limit_failure_charges';

    public function __construct(
        private RateLimiterRegistry $limiters,
        private TokenStorageInterface $tokens,
        private bool $enabled = true,
    ) {
    }

    public function __invoke(ControllerEvent $event): void
    {
        if (!$this->enabled || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        // The tightest answer wins the headers; the first refusal ends the walk, so a request that
        // is already turned away does not spend the budget of the limits listed after it.
        $reported = null;
        $chargeOnFailure = [];

        foreach ($event->getAttributes(RateLimit::class) as $attribute) {
            $limiter = $attribute instanceof RateLimit ? $this->limiterFor($attribute, $request) : null;

            if (!$limiter instanceof LimiterInterface) {
                continue;
            }

            // Consuming no tokens reads the budget without spending it. Such a limit accepts as long
            // as at least one token is left; the spending happens when the request has failed. It
            // is listed for that charge here, and only a request that goes on reads the list.
            if ($attribute->onlyFailures) {
                $limit = $limiter->consume(0);
                $chargeOnFailure[] = $limiter;
            } else {
                $limit = $limiter->consume();
            }

            if ($this->isSpent($attribute, $limit)) {
                $request->attributes->set(self::ATTRIBUTE, $limit);
                $event->setController(fn (): JsonResponse => $this->refuse($limit, $request->getPathInfo()));

                return;
            }

            $reported = $this->tighter($reported, $limit);
        }

        $this->remember($request, $reported, $chargeOnFailure);
    }

    public function onResponse(ResponseEvent $event): void
    {
        $this->chargeFailure($event);

        $limit = $event->getRequest()->attributes->get(self::ATTRIBUTE);

        if (!$limit instanceof \Symfony\Component\RateLimiter\RateLimit) {
            return;
        }

        $headers = $event->getResponse()->headers;
        $headers->set('X-RateLimit-Limit', (string) $limit->getLimit());
        $headers->set('X-RateLimit-Remaining', (string) $limit->getRemainingTokens());
        $headers->set('X-RateLimit-Reset', (string) $limit->getRetryAfter()->getTimestamp());
    }

    private function limiterFor(RateLimit $attribute, Request $request): ?LimiterInterface
    {
        $factory = $this->limiters->get($attribute->policy);

        // An endpoint naming a policy that does not exist is a configuration bug, but it must not
        // take the endpoint down. It is caught by the architecture test that asserts every declared
        // policy is configured.
        return $factory instanceof RateLimiterFactoryInterface ? $factory->create($this->keyFor($attribute, $request)) : null;
    }

    private function isSpent(RateLimit $attribute, \Symfony\Component\RateLimiter\RateLimit $limit): bool
    {
        return $attribute->onlyFailures ? 1 > $limit->getRemainingTokens() : !$limit->isAccepted();
    }

    /**
     * @param list<LimiterInterface> $chargeOnFailure
     */
    private function remember(Request $request, ?\Symfony\Component\RateLimiter\RateLimit $reported, array $chargeOnFailure): void
    {
        if ([] !== $chargeOnFailure) {
            $request->attributes->set(self::PENDING_FAILURES, $chargeOnFailure);
        }

        if ($reported instanceof \Symfony\Component\RateLimiter\RateLimit) {
            $request->attributes->set(self::ATTRIBUTE, $reported);
        }
    }

    /**
     * Spends one token of each `onlyFailures` limit the request passed, if it ended in 401.
     *
     * 401 is how this API answers credentials that did not check out (ProblemJsonExceptionListener
     * maps AccountException::invalidCredentials() to it). A refusal because the account or source is
     * locked is a 422, a correct password on an account that may not sign in is a 403, and a sign-in
     * that goes on to a second-factor challenge is a 200: none of those is a guess.
     *
     * The check before the controller and this charge are two steps, so requests that are in flight
     * together are all let through by the check and each pay afterwards. The excess is bounded by the
     * number of requests the server handles at once, and the limits that are charged up front (the
     * address+username and the username buckets) are unaffected.
     */
    private function chargeFailure(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $pending = $this->pendingCharges($event);

        if ([] === $pending) {
            return;
        }

        // Only once: a response event can be dispatched again for the same request.
        $request->attributes->remove(self::PENDING_FAILURES);

        $reported = $request->attributes->get(self::ATTRIBUTE);
        $reported = $reported instanceof \Symfony\Component\RateLimiter\RateLimit ? $reported : null;

        foreach ($pending as $limiter) {
            $reported = $this->tighter($reported, $limiter->consume());
        }

        // The headers then show the budget as it stands after this failure.
        $request->attributes->set(self::ATTRIBUTE, $reported);
    }

    /**
     * The limiters to charge for this response: none unless it is the main request's 401.
     *
     * @return list<LimiterInterface>
     */
    private function pendingCharges(ResponseEvent $event): array
    {
        $pending = $event->getRequest()->attributes->get(self::PENDING_FAILURES);

        if (!$event->isMainRequest() || !\is_array($pending) || Response::HTTP_UNAUTHORIZED !== $event->getResponse()->getStatusCode()) {
            return [];
        }

        return array_values(array_filter($pending, static fn (mixed $limiter): bool => $limiter instanceof LimiterInterface));
    }

    private function tighter(?\Symfony\Component\RateLimiter\RateLimit $reported, \Symfony\Component\RateLimiter\RateLimit $candidate): \Symfony\Component\RateLimiter\RateLimit
    {
        return !$reported instanceof \Symfony\Component\RateLimiter\RateLimit || $candidate->getRemainingTokens() < $reported->getRemainingTokens()
            ? $candidate
            : $reported;
    }

    /**
     * What the limit counts against.
     *
     * The choice decides who a limit stops, and who it can be turned against:
     *
     *  - `ip+payload` bounds one address trying one value (login: one username). A guesser uses up
     *    only their own bucket, so it cannot be used to keep the owner out.
     *  - `ip` alone bounds one address trying many values: spraying one password over many accounts.
     *  - `payload` alone bounds one value tried from many addresses. It is shared by everyone who
     *    tries it, so its limit must be one that no single address can reach by itself.
     *  - `user+ip` is the same as `ip+payload` for a caller who is signed in (second-factor codes).
     *  - `user` is one signed-in caller's budget, whatever the address.
     *
     * The payload value is hashed, so the limiter's storage never holds a username in plaintext:
     * a Redis dump should not be a user list.
     */
    private function keyFor(RateLimit $attribute, Request $request): string
    {
        // getClientIp() honours trusted proxies. Misconfigure those and every caller shares
        // the load balancer's address, so one user exhausts everyone's budget — the first
        // thing docs/OPERATIONS.md tells you to check.
        $ip = $request->getClientIp() ?? 'unknown';

        return match ($attribute->keyedBy) {
            'user' => 'user:'.$this->currentUserId($request),
            'user+ip' => \sprintf('user:%s|ip:%s', $this->currentUserId($request), $ip),
            'payload' => 'f:'.hash('xxh128', $this->payloadValue($request, $attribute->payloadField)),
            'ip+payload' => \sprintf('ip:%s|f:%s', $ip, hash('xxh128', $this->payloadValue($request, $attribute->payloadField))),
            default => 'ip:'.$ip,
        };
    }

    private function currentUserId(Request $request): string
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof AuthenticatedUser
            ? $user->getUserIdentifier()
            : 'anon:'.($request->getClientIp() ?? 'unknown');
    }

    private function payloadValue(Request $request, ?string $field): string
    {
        if (null === $field) {
            return '';
        }

        $decoded = json_decode($request->getContent(), true);

        if (!\is_array($decoded)) {
            return '';
        }

        $value = $decoded[$field] ?? '';

        // Lower-cased and trimmed so Alice and " alice" share one bucket with alice; otherwise
        // changing the capitalisation or adding a space resets the counter.
        return \is_string($value) ? mb_strtolower(trim($value)) : '';
    }

    private function refuse(\Symfony\Component\RateLimiter\RateLimit $limit, string $instance): JsonResponse
    {
        $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());

        $response = new JsonResponse([
            'type' => 'https://datatracker.ietf.org/doc/html/rfc9457',
            'title' => 'Too Many Requests',
            'status' => Response::HTTP_TOO_MANY_REQUESTS,
            'detail' => \sprintf('Too many requests. Try again in %d seconds.', $retryAfter),
            'instance' => $instance,
        ], Response::HTTP_TOO_MANY_REQUESTS);

        $response->headers->set('Content-Type', 'application/problem+json');
        $response->headers->set('Retry-After', (string) $retryAfter);

        return $response;
    }
}
