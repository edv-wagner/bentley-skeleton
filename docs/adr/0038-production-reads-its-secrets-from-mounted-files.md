# 0038. Production reads its secrets from mounted files

- **Status:** accepted
- **Date:** 2026-09-23
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0050 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

`compose.prod.yaml` mounted four Docker secrets, and the application read none of them.
Grepping `backend/` for `/run/secrets`, `db_password` or `env(file:` found nothing: Doctrine
took `%env(resolve:DATABASE_URL)%`, whose URL carried no password at all, and `APP_SECRET`,
`JWT_PASSPHRASE` and `TOTP_SECRET_KEY` came from the environment — that is, from the `.env`
baked into the image at build time. `docs/SECURITY.md` A05 claims "secrets as Docker secrets,
not environment variables"; the mounts made it look true.

Three further gaps in the same area:

- **The JWT keypair had no production path.** `backend/config/jwt/*.pem` is gitignored *and*
  excluded by `.dockerignore`, so it is not in the image; `JWT_SECRET_KEY` resolves to
  `/app/config/jwt/private.pem`, and `/app` is read-only with no entrypoint to write one.
  A correct deployment could not sign a token.
- **The application database role did not exist.** Nothing created `bentley_app`, gave it a
  password or granted it anything. Worse, the audit grant in `Version20260822184438` is wrapped
  in `IF EXISTS (… current_setting('bentley.app_role', true))`; with the setting unset the
  branch is skipped, the migration reports success, and the append-only guarantee of ADR-0012
  silently does not hold.
- **`pg-backup` pointed `PGPASSFILE` at a raw password file.** libpq expects
  `host:port:db:user:password` there, so the variable was ignored and the dump would fail on
  authentication — in the one procedure that is only ever run when something has gone wrong.

Two more, found by running the thing for the first time rather than by reading it:

- **The database container could not start at all.** `compose.yaml` sets `POSTGRES_PASSWORD`
  and the overlay adds `POSTGRES_PASSWORD_FILE`; compose *merges* environment maps, so both
  were set, and the Postgres entrypoint refuses that combination outright — "both
  POSTGRES_PASSWORD and POSTGRES_PASSWORD_FILE are set (but are exclusive)", on a restart loop.
- **Redis could not write its persistence directory.** `cap_drop: [ALL]` removes
  `DAC_OVERRIDE`, and root without that capability is bound by file permissions like anybody
  else — so the default root process could not write to `/data`, which the image owns as
  `redis:redis`. It died on "Can't open or create append-only dir appendonlydir: Permission
  denied", also on a restart loop.

A third only appears in an image build: `cache:warmup --env=prod` RESOLVES every environment
variable the production configuration names, so a `%env(file:…)%` needs a real file to exist at
build time — and `/dev/null` does not count, because the processor requires a regular file. The
image therefore ships empty stand-ins at the paths compose mounts the secrets on, and the mount
replaces them at runtime. That the runtime value really wins is not assumed: the rehearsal signs
in, which cannot work unless the mounted password reached the driver.

Both had been in the file since it was written. Neither could have been found by reading it,
and both are one command away from being obvious — which is the argument for the rehearsal in
ADR-0036 rather than for more careful reading.

## Decision

Production reads every secret from the file Docker mounts.

| Secret | How it is read |
|---|---|
| `APP_SECRET` | `%env(trim:file:APP_SECRET_FILE)%` in a `when@prod` block |
| `JWT_PASSPHRASE` | same, in `lexik_jwt_authentication.yaml` |
| `TOTP_SECRET_KEY` | same, bound to `SodiumSecretBox` |
| database password | `%env(trim:file:DB_PASSWORD_FILE)%` on discrete DBAL parameters |
| JWT keypair | two more Docker secrets; `JWT_SECRET_KEY` points at `/run/secrets/jwt_private_key` |

`bin/install prod --init` generates what is missing and never overwrites what exists. The
database role, its privileges and the `bentley.app_role` setting are applied by
`docker/postgres/app-role.sql` before migrations and `docker/postgres/app-grants.sql` after,
both idempotent, the second ending in assertions that fail the deploy if the audit log came out
writable.

`trim:` is not cosmetic. `file:` returns the file verbatim, and a trailing newline in a
passphrase or a base64 key changes the value: the login fails with `bad decrypt`, or every
stored secret becomes unreadable. The installer writes with `printf '%s'`, so both ends hold.

## Consequences

### Positive

- The A05 claim in `docs/SECURITY.md` becomes true. A secret read from a file stays in PHP's
  memory; an environment variable is in `docker inspect`, in `/proc/<pid>/environ`, and
  inherited by every child process.
- The JWT keypair exists outside the image, so publishing the image to a registry does not
  publish the private key, and rotating it does not require a rebuild.
- The audit log's append-only property is now *verified* on every deploy rather than assumed.
  It was, demonstrably, not holding.
- `bin/install prod` checks that the private key opens with the stored passphrase, which
  replaces remembering ADR-0029 with a check that names the remedy.
- Two forms of each database credential — raw for `CREATE ROLE`, `.pgpass` for libpq — each in
  the format its consumer actually parses, instead of one file that two consumers disagree
  about.

### Negative

- More secret files: seven, plus the keypair. They are generated by one command and the
  directory is the thing to back up, which `bin/install` says on every deploy.
- `when@prod` blocks mean the production configuration differs from what a developer runs, so a
  mistake there shows up only in production or in the smoke rehearsal. That rehearsal exists
  because of this (ADR-0036).
- The `.pgpass` lines are wildcarded on host, port and database. That is deliberate — renaming
  any of them must not silently break authentication — but it does mean the file authenticates
  that role anywhere it is used.
- Grants are applied by the installer, which contradicts the standing rule in
  `docs/OPERATIONS.md` that "grants live in the migration that creates each table". That rule
  was not true (one migration grants anything, conditionally) and depended on every future
  author remembering. A sweep with an explicit exception list and an assertion is a checked
  invariant instead; `OPERATIONS.md` is corrected to say so.

## Alternatives rejected and why

- **An entrypoint script that exports the secrets into the environment.** The conventional
  answer, and it puts every secret in the process environment — the exposure the Docker-secrets
  control exists to avoid. It also adds a runtime moving part to an image whose design is that
  nothing happens at runtime which could have happened at build time.
- **Generating the JWT keypair into tmpfs at container start.** Each container would sign with
  a different key, so a token minted by one is rejected by the next, and every restart logs
  everyone out.
- **Baking the keypair into the image.** The private key would then be in every registry copy,
  and rotation would mean a rebuild.
- **Putting the database password into `DATABASE_URL`.** It would appear in `docker inspect`,
  in the container's environment, and in any stack trace that prints the DSN.
- **`PGPASSFILE`, which libpq reads.** This was the first implementation, and it was verified
  through PDO on a developer machine before CI rejected it. Docker mounts file-backed secrets
  world-readable — 0644 on Linux, and the `mode:` field of the long syntax is ignored outside
  swarm, which a throwaway compose file confirmed — and **libpq refuses a password file with
  group or world access**. It says so only through "no password supplied", which reads like a
  missing password rather than a rejected file. It passed locally because Docker Desktop
  passes the host's 0600 through a bind mount; the CI rehearsal, running on Linux, is what
  caught it. Discrete parameters have no permission semantics to get wrong.
- **Keeping `url:` in production and adding `password:` beside it.** doctrine-bundle refuses
  outright: "Setting the doctrine.dbal.password option while the url one is defined is not
  allowed." So the production connection is configured from discrete parameters, and
  `DATABASE_URL` moves into the `when@dev` and `when@test` blocks.
- **Creating the role in `docker/postgres/init/`.** Those files run only on a virgin data
  directory, so an existing installation would never get the role, the setting or the grants.

## Reversal cost

Moderate. The `when@prod` blocks and the compose secret wiring come out together; an instance
already running would need its secrets moved back into the environment before the next deploy,
and the JWT keypair relocated into the container. No data migration, no API change.

## Implemented by

- `compose.prod.yaml` — the secret set, `PGPASSFILE`, the readiness healthcheck override, the
  `pg-backup` credential fix
- `backend/config/packages/framework.yaml`, `lexik_jwt_authentication.yaml`,
  `backend/config/services.yaml` — the `when@prod` blocks
- `docker/postgres/app-role.sql`, `docker/postgres/app-grants.sql`
- `bin/install` — generation, the keypair/passphrase agreement check, and the SQL it applies
- `compose.yaml` — the `db` healthcheck, which named the development role and database
- `compose.prod.yaml` — `POSTGRES_PASSWORD: !reset null`, and redis running as `user: redis`
