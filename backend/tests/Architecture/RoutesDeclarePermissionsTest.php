<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Every route declares its authorization, and every public one is a listed decision.
 *
 * This walks the REAL compiled router, which is what makes it complementary to the PHPStan
 * rule rather than a duplicate of it:
 *
 *  - `ControllerMustHaveIsGrantedRule` reads source and catches a MISSING attribute. It cannot
 *    know whether a route exists for the class, and it cannot judge whether `PUBLIC_ACCESS` is
 *    appropriate.
 *  - This test sees what is actually reachable, and holds the set of public endpoints to an
 *    explicit list. Changing an endpoint from a permission to `PUBLIC_ACCESS` is a one-word
 *    edit that looks harmless in a diff; here it fails until someone adds it to the list,
 *    which turns "quietly made public" into "deliberately made public".
 *
 * The behavioural half — that anonymous callers are actually refused — lives in the IDOR
 * suite. Both are needed: an endpoint can carry the right attribute and still leak, and an
 * endpoint can refuse anonymous callers for incidental reasons while carrying no attribute at
 * all. (That second case is not hypothetical: a controller taking a non-nullable
 * `#[CurrentUser]` argument answers 401 whether or not it declares a permission, which is
 * exactly why the behavioural check alone is not enough.)
 *
 * It walks every route under /api/, not only the ones whose controller lives in App\Api. A
 * bundle can register a route there too, and its controller carries no attribute this repo
 * controls — that is how nelmio's /api/doc.json was public in production without any check
 * noticing (ADR-0054). A third-party route under /api/ either does not exist in this
 * environment, or is listed in INTENTIONALLY_PUBLIC with the reason.
 *
 * No #[CoversNothing] here, deliberately. It reads as "this test targets no particular
 * class", but what it actually tells PHPUnit is "record no coverage from this test" — which
 * silently zeroed the entire functional suite's contribution to the coverage report, and made
 * the coverage gate measure a fraction of what the tests actually exercise.
 */
final class RoutesDeclarePermissionsTest extends KernelTestCase
{
    /**
     * Endpoints that are public on purpose.
     *
     * Every entry is a decision someone made and can be asked about. Adding one should feel
     * like a decision — which is the entire reason this list is hand-written rather than
     * derived.
     *
     * @var array<string, string> route name => why
     */
    private const array INTENTIONALLY_PUBLIC = [
        'auth_login' => 'The caller has no credentials yet; that is the point.',
        'auth_refresh' => 'The access token has expired by definition; the refresh cookie is the credential.',
        'auth_logout' => 'Must always clear cookies, even with an invalid session, or a client can be stranded.',
        'health_live' => 'An orchestrator has no credentials, and an authenticated liveness probe means no liveness probe.',
        'health_ready' => 'Same as health_live.',
        'health_disposable' => 'A test runner asking whether it may wipe this database holds no credentials; it answers one boolean, and only ever "yes" where there is nothing to protect.',
        'metrics' => 'A Prometheus scraper has no credentials; restricted by IP instead, and 404s outside the allow-list.',
    ];

    public function testEveryRouteDeclaresAPermission(): void
    {
        $undeclared = [];

        foreach ($this->applicationRoutes() as $name => $controller) {
            // A bundle's controller cannot carry our attribute; the next test holds those.
            if ($this->isOwnController($controller) && null === $this->declaredPermission($controller)) {
                $undeclared[] = \sprintf('%s (%s)', $name, $controller);
            }
        }

        self::assertSame([], $undeclared, \sprintf(
            "These routes are reachable but declare no #[IsGranted], so they are silently public:\n  %s\n"
            .'Declare the permission each one requires, or #[IsGranted(\'PUBLIC_ACCESS\')] if it is '
            .'genuinely public — and then add it to INTENTIONALLY_PUBLIC here (INV-11).',
            implode("\n  ", $undeclared),
        ));
    }

    public function testNoThirdPartyRouteUnderApiIsSilentlyPublic(): void
    {
        $unlisted = [];

        foreach ($this->applicationRoutes() as $name => $controller) {
            if (!$this->isOwnController($controller)
                && null === $this->declaredPermission($controller)
                && !isset(self::INTENTIONALLY_PUBLIC[$name])) {
                $unlisted[] = \sprintf('%s (%s)', $name, $controller);
            }
        }

        self::assertSame([], $unlisted, \sprintf(
            "These routes under /api/ belong to a bundle, not to App\\Api, and carry no #[IsGranted]:\n  %s\n"
            .'The firewall lets every /api/ path through to the endpoint, so a bundle route there is '
            .'public in every environment it is registered in. Register it for dev only (when@dev in '
            .'config/routes/), or — if it really must be public — add it to INTENTIONALLY_PUBLIC with '
            .'the reason (INV-11, ADR-0054).',
            implode("\n  ", $unlisted),
        ));
    }

    public function testOnlyTheListedRoutesArePublic(): void
    {
        $unexpected = [];

        foreach ($this->applicationRoutes() as $name => $controller) {
            if ('PUBLIC_ACCESS' === $this->declaredPermission($controller) && !isset(self::INTENTIONALLY_PUBLIC[$name])) {
                $unexpected[] = \sprintf('%s (%s)', $name, $controller);
            }
        }

        self::assertSame([], $unexpected, \sprintf(
            "These routes are PUBLIC_ACCESS but are not listed as intentionally public:\n  %s\n"
            .'Changing an endpoint from a permission to PUBLIC_ACCESS is a one-word edit that '
            .'reads as harmless. If it really should be public, add it to INTENTIONALLY_PUBLIC '
            .'with the reason; if not, restore its permission.',
            implode("\n  ", $unexpected),
        ));
    }

    public function testTheIntentionallyPublicListHasNoStaleEntries(): void
    {
        $routes = $this->applicationRoutes();
        $stale = array_diff(array_keys(self::INTENTIONALLY_PUBLIC), array_keys($routes));

        self::assertSame([], array_values($stale), \sprintf(
            'These routes no longer exist but are still listed as intentionally public: %s. '
            .'A stale exemption is how a future endpoint reusing the name becomes public by '
            .'accident.',
            implode(', ', $stale),
        ));
    }

    /**
     * Every route this application answers under its authorization rules: its own controllers
     * wherever they are mounted (the health probes and /metrics live outside /api/), and every
     * route under /api/ whoever registered it.
     *
     * @return array<string, string> route name => controller class, or the controller string
     *                               as routed when it is not a class (a bundle's service id)
     */
    private function applicationRoutes(): array
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);

        $routes = [];

        foreach ($router->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            $controller = \is_string($controller) ? $controller : '';
            $class = str_contains($controller, '::') ? (string) strstr($controller, '::', true) : $controller;

            if ($this->isOwnController($class) || str_starts_with($route->getPath(), '/api/')) {
                $routes[$name] = '' === $class ? '(no controller)' : $class;
            }
        }

        return $routes;
    }

    private function isOwnController(string $controller): bool
    {
        return str_starts_with($controller, 'App\\Api\\') && class_exists($controller);
    }

    /**
     * A controller that is not a class — nelmio's routes point at a service id — declares
     * nothing, which is exactly what makes it silently public.
     */
    private function declaredPermission(string $controller): ?string
    {
        if (!class_exists($controller)) {
            return null;
        }

        $reflection = new ReflectionClass($controller);
        $attributes = $reflection->getAttributes(IsGranted::class);

        if ($reflection->hasMethod('__invoke')) {
            $attributes = [...$attributes, ...$reflection->getMethod('__invoke')->getAttributes(IsGranted::class)];
        }

        foreach ($attributes as $attribute) {
            $arguments = $attribute->getArguments();
            $value = $arguments['attribute'] ?? $arguments[0] ?? null;

            if (\is_string($value)) {
                return $value;
            }
        }

        return null;
    }
}
