# 0040. The OpenAPI description is a development tool, not a production endpoint

- **Status:** accepted
- **Date:** 2026-09-28
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0054 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

NelmioApiDocBundle generates an OpenAPI description of every route and was installed with its
recipe defaults: the bundle enabled in every environment and the route `app.swagger` →
`GET /api/doc.json` registered in every environment. Phase 4 (9c2f9e4, authentication and the
error contract) then added an explicit `access_control` entry `^/api/doc → PUBLIC_ACCESS` to
`security.yaml` by hand. The route was public by default, but that rule was a local decision
to keep it public, and nobody questioned it afterwards. Production therefore handed any
anonymous caller a complete map of the API — every path, method, parameter and response
shape, including the administration endpoints the caller could never use.

Nothing checked for this. INV-11 ("every endpoint declares its permission") is enforced by
`ControllerMustHaveIsGrantedRule`, which reads `src/Api`, and by
`RoutesDeclarePermissionsTest` and `IdorRegressionTest`, which walk the router but skipped every
route whose controller does not start with `App\Api\`. nelmio's controller is a service id,
so its route fell through all three.

Nobody uses the file at runtime. The SPA does not read it, no client is generated from it, and
`docs/ENDPOINTS.md` is built from the router by `make docs`, not from the OpenAPI output.

## Decision

`/api/doc.json` is registered for the `dev` environment only (`when@dev` in
`config/routes/nelmio_api_doc.yaml`); `prod` and `test` answer 404. The `^/api/doc` entry
leaves `security.yaml`.

`RoutesDeclarePermissionsTest` now walks every route, whoever registered it and wherever it
is mounted: Caddy hands `/api/*`, `/health/*`, `/metrics` and `/index.php` (Symfony's `/`) to
Symfony, and `access_control` restricts no path, so the reachable surface is every route
Symfony registers. A bundle route without `#[IsGranted]` fails the build unless it is listed in
`INTENTIONALLY_PUBLIC` with its reason. A negative control in the same test hands the check a
router with a bundle route on every build, so a regression in the walk cannot pass silently. The deploy-smoke rehearsal asserts that the production
image answers 404 on `/api/doc.json`.

## Consequences

### Positive

- The production API no longer describes itself to anonymous callers. Obscurity is not the
  control — every endpoint still authorizes itself — but there is no reason to hand out the
  map, and several of the listed endpoints are ones only an administrator reaches.
- The gap that let it happen is closed for the next bundle too: a third-party route, under
  `/api/` or anywhere else, is now a build failure until someone decides about it.
- Four checks agree: the functional test (test env, 404), the route test (no silent public
  route), deploy-smoke (the real production image, 404), and the e2e job (the dev stack still
  answers 200 with the description).

### Negative

- There is no way to fetch the description of a running production deployment. Anyone who
  needs it for a client or a partner generates it from a dev stack of the same revision, or
  runs `bin/console nelmio:apidoc:dump` against a checkout. For a single-tenant application
  with one SPA client that has not been needed so far.
- The bundle is still loaded in every environment (its services, its config); only the route
  is gated. That is some dead weight in production, accepted to keep the change small.
- The route test's guarantee depends on the test environment registering the same routes as
  production. A bundle route registered under `when@prod` only would not be seen by it; the
  deploy-smoke probe covers `/api/doc.json` specifically, not that class of mistake.

## Alternatives rejected and why

- **Keep it public, it is only documentation.** It is documentation of the attack surface,
  given to people who have no account. The one audience that needs it — developers — has a
  dev stack.
- **Protect it with a permission instead of removing the route.** A permission needs an
  `#[IsGranted]` we cannot put on a bundle controller, so it would have to go back into
  `access_control` — the second, path-based authorization system that `security.yaml`
  deliberately avoids, and that no test or inventory walks.
- **Enable the bundle in dev only (`bundles.php`).** The cleaner end state, but
  `config/packages/nelmio_api_doc.yaml` would then fail to load in prod and test and need a
  `when@dev` wrapper of its own. Gating the route achieves the security property in one
  file; removing the bundle from production can follow if its weight ever matters.
- **Blanket-exempt bundle routes in the route test.** That is precisely the rule that hid this
  one. Each future hit gets looked at on its own.

## Reversal cost

Cheap. Move the route out of `when@dev`, add `app.swagger` to `INTENTIONALLY_PUBLIC` with a
reason, delete `ApiDescriptionIsNotServedTest`, and drop the path from the deploy-smoke 404
list. The `access_control` line need not come back: `^/api/ → PUBLIC_ACCESS` already covers
the path. `docs/ENDPOINTS.md` does not change and its test does not object, because the
inventory lists this application's own controllers only (`EndpointInventoryGenerator::lists()`,
which `DocumentGeneratorTest` filters with too). No data, no client contract.

## Implemented by

- `backend/config/routes/nelmio_api_doc.yaml` — the route under `when@dev`
- `backend/config/packages/security.yaml` — the `^/api/doc` entry removed
- `backend/tests/Architecture/RoutesDeclarePermissionsTest.php` — every route, with a negative control
- `backend/tests/Functional/Platform/ApiDescriptionIsNotServedTest.php` — 404 outside dev
- `.github/workflows/deploy-smoke.yml` — the production image answers 404
- `.github/workflows/e2e.yml` — the dev stack still serves it
- `backend/tests/Integration/Docs/DocumentGeneratorTest.php` and
  `EndpointInventoryGenerator::lists()` — the nelmio skip removed; the test filters routes by
  the generator's own rule
- `README.md` — the API description is at `/api/doc.json`, in the dev stack only
