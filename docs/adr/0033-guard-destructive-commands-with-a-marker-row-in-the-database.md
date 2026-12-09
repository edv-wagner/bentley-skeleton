# 0033. Guard destructive commands with a marker row in the database

- **Status:** accepted
- **Date:** 2026-09-22
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0045 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

The e2e suite destroys data. `make fixtures` purges every table before it writes the demo
dataset, `make db-reset` drops the database outright, and the specs themselves create and
change records and change what the `viewer` account may do. That is correct for a
scratch database and catastrophic for any other one.

Which database it hits is decided by `E2E_BASE_URL` and `DATABASE_URL` — two strings a person
types. Nothing in the repository checked what was on the other end.

What made the existing protections insufficient:

- **The fixtures bundle is registered for `dev` and `test` only** (`config/bundles.php`), so
  `doctrine:fixtures:load` does not exist under `APP_ENV=prod`. That guards the production
  *container*, and the realistic accident is not the production container. It is a local
  development container — `APP_ENV=dev`, fixtures bundle loaded, every destructive command
  available — whose `DATABASE_URL` points at a production database. Everything about that
  process says "disposable" while the data on the other end is not.
- **The demo password would not work in production**, so most specs would fail at sign-in.
  A suite that fails is not the same as a suite that did no damage: `make fixtures` purges
  before the first test runs.
- **`compose.prod.yaml` is an overlay, not a separate stack.** Production starts with
  `-f compose.yaml -f compose.prod.yaml`, so anything set in the base file is inherited and
  must be explicitly overridden. A "this is disposable" flag in `compose.yaml` would be on by
  default everywhere, and safe only as long as nobody forgets a line in the overlay.

The common failure of all the environment-based options is that they describe the process
rather than the data, and the process is exactly what is misconfigured in the accident.

## Decision

A database states its own disposability: a single row in `disposable_database`, written only
by `bin/console app:database:mark-disposable` (`make db-mark-disposable`).

Destructive console commands are refused unless that row exists, by
`RefuseDestructiveCommandsSubscriber` on `ConsoleEvents::COMMAND` — before the command runs.
Playwright asks the same question over `GET /health/disposable` in `globalSetup` and aborts
the whole suite on anything other than `200 {"disposable": true}`.

The migration creates the table everywhere, production included. The table is not the mark;
the row is. Production is migrated like everything else and simply never gets a row.

## Consequences

### Positive

- The guarantee holds regardless of `APP_ENV`, of which compose files were used, and of which
  container issues the command — because the answer comes from the database being destroyed.
- A production database cannot be marked by accident: it takes a named command, run by a
  person, against that database.
- Failing to mark a scratch database costs an error message naming the fix. The two failure
  directions are deliberately asymmetric; "we could not tell" always means "do not touch it".
- `doctrine:fixtures:load` run by hand is guarded, not only the Makefile target.
- The e2e suite refuses a target that cannot prove itself, including a deployment too old to
  have the route — a 404 and an unreachable host land on the same "stop".

### Negative

- One more step when setting up a fresh stack: `make db-mark-disposable` between `make
  migrate` and `make fixtures`. Documented in the README, and `make db-reset` re-marks the
  database it just recreated, having proved on the dropped one that it was a scratch database.
- `doctrine:database:drop` and `doctrine:schema:update` are now refused in production too.
  Destroying a production database remains possible with `psql`, deliberately; what is no
  longer possible is doing it as a side effect of a test run.
- A guard that lives in the application can be removed by editing the application. This
  protects against mistakes, not against a determined operator — and mistakes are the threat.
- `/health/disposable` is a third unauthenticated route. It discloses one boolean, and the
  only interesting answer is true, which is only ever true where there is nothing to protect.

## Alternatives rejected and why

- **An environment variable (`E2E_DISPOSABLE`) set in `compose.yaml`, unset in the prod
  overlay.** Inherited by production by default, and safe only while nobody forgets the
  override. It also fails the actual accident: a dev container pointed at a production
  database has the variable set and the data still matters.
- **Refusing when `APP_ENV=prod`.** Same blind spot, and the loudest possible false sense of
  security: the dangerous container is a `dev` one.
- **An allow-list of hostnames in `playwright.config.ts` (localhost only).** Client-side, so
  it protects nothing the client does not run — `doctrine:fixtures:load` by hand walks past
  it — and a production stack reached through an SSH tunnel is `localhost`.
- **A check inside `AppFixtures::load()`.** Too late by construction: `ORMExecutor` purges
  every table and *then* calls the fixture class. It stays as a second line for callers that
  bypass the console, with a comment saying it is not the one that arrives in time.
- **Treating an empty database as disposable, so fresh clones need no marking.** It removes
  the setup step at the price of letting the fixtures load demo accounts — with a published
  password — into a freshly provisioned production database. The convenience is not worth it.
- **A separate database user without DROP/TRUNCATE for e2e runs.** Genuine defence in depth
  and compatible with this, but it does not stop the suite from writing application data
  through the API, which is half of what the run does.

## Reversal cost

Cheap. Drop the listener, the endpoint, the `globalSetup` line and the Makefile prerequisites;
the table can stay until the next migration. No API contract and no client depends on it.

## Implemented by

- `backend/src/Platform/Application/DisposableDatabaseMarker.php` — the port, and why the mark
  belongs to the data rather than the environment.
- `backend/src/Platform/Infrastructure/Database/DoctrineDisposableDatabaseMarker.php`
- `backend/src/Platform/Infrastructure/Console/RefuseDestructiveCommandsSubscriber.php`
- `backend/src/Platform/Infrastructure/Console/MarkDatabaseDisposableCommand.php`,
  `AssertDatabaseDisposableCommand.php`
- `backend/src/Api/Platform/CheckDisposableDatabaseController.php`
- `backend/migrations/Version20260922180000.php`
- `frontend/e2e/guard.ts`, `frontend/playwright.config.ts`
- `Makefile` — `db-assert-disposable`, `db-mark-disposable`, and the prerequisites on
  `fixtures` and `db-reset`
