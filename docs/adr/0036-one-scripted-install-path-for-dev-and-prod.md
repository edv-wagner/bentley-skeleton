# 0036. One scripted install path for dev and prod

- **Status:** accepted
- **Date:** 2026-09-23
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0048 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

There was no written path from `git clone` to a running instance.

For development the steps existed, spread across `README.md`, the closing banner of
`bin/new-project` and `.github/workflows/e2e.yml` — and they contain traps that each new
person rediscovers:

- `make up migrate` in one invocation runs the migration **on the host**, because the Makefile
  decides host-versus-container by shelling out once, when it parses the file. `up` starting
  the stack afterwards does not change a variable that was already resolved.
- `make fixtures` refuses until the database is marked disposable (ADR-0033), and the table
  that mark lives in comes from a migration — so the order is migrate, mark, fixtures, and any
  other order fails with a message about something else.
- `/app/vendor` is an anonymous volume. Without `--renew-anon-volumes` a rebuild keeps
  yesterday's dependencies, and the symptom is a missing class from a package that is plainly
  in `composer.json`.

For production it was worse than undocumented: `docs/OPERATIONS.md` described a deploy whose
pieces did not exist. Three of them, each fatal on its own — no published image, no way for
the application to read the secrets that were mounted for it, and no application database role
(ADR-0037, ADR-0038). A fourth surfaced while building this: with no fixtures in production
and no self-registration (ADR-0024), a correct deployment produced a system nobody could log
into.

## Decision

One script, `bin/install <dev|prod>`, is the supported way to bring an instance up, and
`.github/workflows/deploy-smoke.yml` runs the production half of it on every pull request.

The mode is positional and has no default: a defaulted mode is how somebody runs the
development path against a production host.

The script never calls `make` — it goes to `docker compose` directly, which is what avoids the
parse-time trap above. The development sequence is transcribed from `e2e.yml`, the only place
in the repository that brings the whole stack up and is proven on every pull request.

## Consequences

### Positive

- The deploy sequence is executable rather than narrated, and the CI rehearsal means it is the
  *tested* one — a README can rot silently, this cannot.
- Every refusal names the command that fixes it. The failure mode of an installer is somebody
  reading it to find out what it wanted.
- Idempotent per phase, so the same script serves the first install and every later deploy.
  A re-run loads fixtures only into a database with no users: "idempotent" must not mean
  "wipes the developer's data on every run".
- The production path asserts rather than assumes. Readiness, the append-only audit grant, and
  `/health/disposable` reporting false are checked against the running system, so a deploy that
  quietly lost one of them fails instead of shipping.

### Negative

- A second place knows the deploy sequence, next to `e2e.yml`. The smoke job is the mitigation:
  the script is now the path CI exercises, so the two cannot drift silently for long.
- 500 lines of bash is a thing that can rot. It is checked by shellcheck and exercised end to
  end, which is more than the prose it replaces ever was.
- The script's refusals will occasionally be wrong for somebody's environment, and `--yes`
  is the escape hatch. That is deliberate: the alternative is refusing nothing.

## Alternatives rejected and why

- **More `make` targets.** The trap that started this is *in* make: `IN_APP` is resolved when
  the Makefile is parsed, so a target that starts the stack cannot change where later targets
  run. `make install` remains, as a one-line wrapper around the script.
- **Ansible, or any configuration-management tool.** One host, one compose stack, and a tool
  nobody here runs day to day is a tool that is wrong when it is needed at three in the
  morning. Revisit if a second host appears.
- **A `docker compose run` entrypoint that installs itself.** The installer has to run before
  the stack exists (secrets, the database role) and after it is up (migrations, the admin), so
  it cannot live inside it.
- **Separate scripts for dev and prod.** They share the preflight, the readiness poll and the
  console plumbing; two files would drift, and the interesting differences would be harder to
  see than they are in one file with two phase lists.

## Reversal cost

Cheap. Delete `bin/install` and `deploy-smoke.yml`; the Makefile targets it wraps are all still
there. Nothing else depends on it.

## Implemented by

- `bin/install` — the script, with the reasoning at each phase
- `.github/workflows/deploy-smoke.yml` — the production rehearsal against a local registry
- `Makefile` — `make install`
- `backend/src/Account/Application/Service/BootstrapAdministratorService.php` and
  `backend/src/Account/Infrastructure/Console/CreateAdminCommand.php` — the first administrator
- `README.md`, `CLAUDE.md`, `docs/OPERATIONS.md`
