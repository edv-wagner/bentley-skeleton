# Operations

Running this in production: deploy, roll back, restore, observe.

---

## Topology

One application image (ADR-0004): FrankenPHP serving the API and the built SPA. Postgres and
Redis alongside. TLS terminates at an ingress in front of the stack; the container speaks
plain HTTP on `:80` and publishes nothing else.

```
ingress (TLS) ──▶ app (FrankenPHP)  ──▶ db     (Postgres 18)
                                    └──▶ redis  (Redis 8)
```

`migrate` is a one-shot service gated before `app` starts. `pg-backup` is behind a profile
and runs on demand.

## What is different in production

`compose.prod.yaml` is an overlay, not a separate stack. It exists to reduce what a
compromised container can do:

| Setting | Why |
|---|---|
| `image:` pinned by **digest** | A tag is mutable — `:1.4.2` can point at different bytes tomorrow, so a rollback to a tag is not guaranteed to be a rollback |
| `read_only: true` | The filesystem is immutable at runtime; only `/app/var`, `/tmp`, `/data`, `/config` are tmpfs. This is why the cache is warmed at build time |
| `cap_drop: [ALL]` | `NET_BIND_SERVICE` is added back, and only because FrankenPHP binds `:80` as a non-root user |
| `no-new-privileges` | A setuid binary cannot escalate |
| Docker secrets | Passwords arrive as files, not environment variables — env leaks into `docker inspect`, crash dumps and child processes |
| `env_file: ./backend/.env` | The deployment's own configuration reaches the container at runtime. The image carries no `.env`, so nothing in it can quietly decide a setting (ADR-0041) |
| Resource limits | One runaway container cannot starve the host |
| No published ports | Only the ingress is reachable |
| Separate DB roles | The app is **not** the schema owner — see below |

## Database roles

Two roles, deliberately:

- **owner** (`bentley_owner`) — owns the schema. Migrations run as this role.
- **application** (`bentley_app`) — DML only. It cannot alter the schema, and holds
  **INSERT only** on `security_event` (ADR-0012), so an attacker with application-level code
  execution still cannot rewrite the audit trail.

Grants are applied by `bin/install prod`, not by migrations. That is a correction: this
paragraph used to say they lived in the migration that creates each table, and exactly one
migration grants anything — conditionally, on a setting nothing set, so it granted nothing at
all (ADR-0038).

`docker/postgres/app-grants.sql` runs after every migration: a blanket DML grant on every
table, then the append-only exception on `security_event` and the read-only exception on
`doctrine_migration_versions`, then assertions that both exceptions held. Add an audit-like
table and add it to that exception list — the assertion is what tells you if you forget.

The role names are `DB_OWNER` and `DB_USER`; set them before the first install to choose others,
and on every later run. `bin/install prod` records the names it used in `./.env`.

---

## First install

```bash
git clone git@github.com:edv-wagner/bentley-skeleton.git && cd bentley-skeleton
cp backend/.env.example backend/.env    # then set the production values, listed below
./bin/install prod --init --version v1.2.3 --admin <your-username>
```

`--init` is what permits the script to mint secrets. Every later deploy runs without it, so a
routine deploy cannot re-roll a key and log everyone out. It prints the administrator's
temporary password once; there is no way to ask for it again.

Beyond the template's defaults, `backend/.env` must set `APP_ENV=prod`,
`SECURITY_HSTS_ENABLED=1`, `SECURITY_HSTS_MAX_AGE` (start with `300`, see
[HSTS](#hsts-roll-it-out-in-steps)), a real `CORS_ALLOW_ORIGIN`, `TRUSTED_HOSTS`,
`TRUSTED_PROXIES`, `DEFAULT_URI` and `METRICS_ALLOWED_CIDRS`. The secret slots
(`APP_SECRET`, `JWT_PASSPHRASE`, `TOTP_SECRET_KEY`) stay **empty**: production reads them from
`docker/secrets/`. What the installer checks, and when, is described in the next section.

`docker/secrets/` is then the directory to back up. Losing `jwt_private_key` signs everyone
out; losing `totp_secret_key` makes every enrolled second factor unreadable, with no way back
(ADR-0029, ADR-0038).

## Configuration: `backend/.env`

`compose.prod.yaml` hands `backend/.env` to `app` and `migrate` as environment variables
(`env_file`). It is the **only** source of the non-secret settings: the image carries no `.env`
of its own (ADR-0041). Until then the container read a `.env` baked into the image at build
time and never saw this file, so production ran with HSTS off and `DEFAULT_URI` on localhost
while `backend/.env` said otherwise.

What follows from that:

- **A change takes effect with `bin/install prod`.** Compose sees the changed environment and
  recreates the containers. Editing the file alone changes nothing.
- **Every key the template names must be present.** A missing key is not a default; the
  container fails to boot with `Environment variable not found`. After an upgrade, compare the
  file with `backend/.env.example` — the installer names what is missing, and refuses before it
  replaces anything.
- **No secrets in it.** Everything in it is visible in `docker inspect`.
- **No `${…}` and no `$(…)` in values.** Compose reads the file here, not Symfony. It resolves
  `${…}` against the service definition rather than against the file, and it does not run
  commands. `compose.prod.yaml` sets `REDIS_URL` and `LOCK_DSN` itself for that reason.
- **Values `compose.prod.yaml` sets win.** The topology (`DB_HOST`, `REDIS_URL`, …) and the
  secret paths stay in the overlay, out of an operator's hands.

`bin/install prod` checks the file and then the values the application actually sees:

| When | What | On failure |
|---|---|---|
| Before anything else | Every template key is present; the three secret slots are empty | Refuses |
| After pinning the image, **before anything is replaced** | A throwaway container of the new image (`compose run`) resolves every variable the configuration names (`lint:container --resolve-env-vars`) | Refuses, **even with `--yes`** |
| Same moment, same container | It reads the configuration exactly as the application boots it: HSTS on, `CORS_ALLOW_ORIGIN` and `DEFAULT_URI` not on localhost, `TRUSTED_HOSTS` not open (an empty entry counts), `LOCK_DSN` set | Refuses; the running deployment is untouched |
| After `compose up` | The same reading, from the running container | Refuses — this is the proof, not the gate |
| After `compose up`, once ready | Asks the running application on loopback with a forced `Host` header: the host of `DEFAULT_URI` must not get 400, a made-up name must get 400 (`TRUSTED_HOSTS`, ADR-0043) | Refuses; the new container is already live, so fix the value and run `bin/install prod` again |

`--yes` turns each refusal into a warning, except the one about resolving variables. That one
cannot be waved through: `compose up` replaces the `app` container *before* `migrate` runs, so
an image that cannot boot would leave nothing running. `bin/install prod --check` runs the
file check and, on a host that has deployed before, the throwaway-container checks against the
pinned image.

**Compatibility.** An image built after ADR-0041 needs a `compose.prod.yaml` from the same
version or later: an older overlay does not pass `backend/.env`, and the new image then has
no configuration at all — `migrate` fails on the first missing variable. Update the checkout
first, then deploy the image. The other way round works: an older image under the new overlay
still prefers the real environment over its baked-in `.env`.

### HSTS: roll it out in steps

A browser that has seen `Strict-Transport-Security` refuses plain http for `max-age` seconds,
and refuses to let anybody click past a certificate error for as long. `includeSubDomains`
covers only subdomains of the host that sends it; there is no `preload`.

1. `SECURITY_HSTS_MAX_AGE=300`, deploy, check a response: `curl -sI https://<host>/api/v1/auth/me`.
2. After a day without findings: `86400`.
3. After a week: `31536000`.

**The way back is `SECURITY_HSTS_MAX_AGE=0`, not `SECURITY_HSTS_ENABLED=0`.** Zero makes every
browser that sees it forget the policy; switching HSTS off merely stops sending the header, and
every browser that already stored it keeps it until it expires. The SPA itself is served by
the web server in the container, not by Symfony, and does not carry the header.

## Deploy

```bash
./bin/install prod --version v1.2.3
```

It resolves the version tag to a digest through the registry, pins it, applies the database
role and its privileges, runs migrations, verifies readiness and the append-only audit grant,
and prints what it deployed. Idempotent — run it as often as you like.

The underlying command is unchanged, and the installer writes `APP_IMAGE` into `./.env` so
every later `docker compose … ps` or `logs` resolves to the same image:

```bash
docker compose -f compose.yaml -f compose.prod.yaml up -d
```

The order is enforced by compose, not by you: `migrate` runs to completion, then `app`
starts, and `app` only becomes healthy once `/health/ready` reports database, cache and
migrations all up.

**Migrations must be backward compatible with the code currently running.** During any
rollout both versions exist at once. A destructive change is therefore two deploys:

1. Deploy code that no longer reads the column.
2. Deploy the migration that drops it.

Doing it in one deploy takes an outage for the duration of the rollout.

### After a release that adds a permission

A permission is declared in code and reaches the database only when it is synced; a new one is
granted to nobody until somebody does that. `bin/install prod` syncs the catalogue on every
deploy. Then assign the new permission, in the admin area, to whoever is meant to hold it. Until
then the feature behind it is refused to everybody (403), which is the safe direction. Name the
permission in the pull request that adds it, so the operator knows to assign it.

## Roll back

The previous digest is in `.deploy-history`, recorded at the only moment anybody knows it —
the deploy that replaced it. `bin/install prod` prints the rollback line when it finishes:

```bash
./bin/install prod --image ghcr.io/edv-wagner/bentley-skeleton@sha256:<previous-digest>
```

This rolls back **code only**. Rolling a migration back is a separate, deliberate act
(`doctrine:migrations:migrate prev`) and is only safe if that migration was reversible —
which CI proves for every migration by running it up and then down on a scratch database.

If a migration is *not* safely reversible, the honest answer is roll forward with a fix.

## Backup and restore

```bash
docker compose -f compose.yaml -f compose.prod.yaml --profile backup run --rm pg-backup
```

A dump holds everything in the database: password hashes, the encrypted TOTP secrets, the
recovery-code hashes and the whole audit trail. Treat it like the secrets in `docker/secrets/`.
The `pg-backup` service writes it with `umask 077`, so a new file is `0600` and owned by root.
The directory is yours to protect: create `BACKUP_DIR` (default `./backups`) before the first run,
owned by the account that runs the backups and closed to everyone else, and check an existing one.

```bash
install -d -m 0700 "${BACKUP_DIR:-./backups}"
chmod 0700 "${BACKUP_DIR:-./backups}"        # an existing directory
chmod 0600 "${BACKUP_DIR:-./backups}"/*.dump   # dumps written before this was set up
```

Docker creates a bind-mounted directory that does not exist as `root` with the default mode
(`0755`), which is why the directory has to exist, with the right mode, before the first run.
Copy dumps off the host only to storage that is encrypted and access-controlled.

**Practise the restore.** An untested backup is a hope, not a backup:

```bash
createdb -T template0 bentley_restore_test
pg_restore --dbname=bentley_restore_test --clean --if-exists ./backups/bentley-<stamp>.dump
psql -d bentley_restore_test -c 'SELECT count(*) FROM "user";'
```

Do this on a schedule, not after an incident. Restore-time surprises — a missing extension, a
role that does not exist on the target, an ownership mismatch — are all discoverable in
advance and none of them are discoverable from the dump alone.

## Scheduled jobs

The stack runs no scheduler: one command is meant to be run periodically, from the host, by
whatever you use for that (cron, a systemd timer).

```bash
docker compose -f compose.yaml -f compose.prod.yaml exec -T app php bin/console app:gdpr:purge
```

It removes refresh tokens that expired more than 30 days ago (`--before` moves that cutoff) and the
per-source sign-in failure counts whose last failure is more than 24 hours old and that are not
locked (ADR-0054). Both hold a session's or a source's address next to an account, so removing them
is data minimisation. Once a day is plenty. Left unscheduled, nothing breaks; the tables only grow.
It does not touch `security_event`, which the application role cannot delete from (ADR-0012).

## Rotating secrets

Files in `docker/secrets/`, never committed (`.gitignore` covers them).

- `app_secret` — rotating it invalidates signed/serialized values derived from it.
- `jwt_passphrase` — **rotating this invalidates every access token immediately.** Users are
  refreshed back in transparently by the SPA's single-flight refresh, provided the refresh
  cookies still validate.
- `db_password`, `db_owner_password` — rotate in Postgres first, then update the file, then
  recreate the containers.

---

## Observability

| Endpoint | Purpose |
|---|---|
| `/health/live` | Is the process wedged? Checks **nothing** else — see below |
| `/health/ready` | Should this replica receive traffic? Database, cache, migration state |
| `/metrics` | Prometheus. IP-restricted |

`/metrics` is also checked against `TRUSTED_HOSTS` (ADR-0043). Only `127.0.0.1` and `localhost` are
always allowed, so a scraper that reaches the container by its compose service name sends
`Host: app` and gets 400, although its address is in `METRICS_ALLOWED_CIDRS`. Either the scraper
sends the public domain as its `Host`, or its name goes into the pattern:
`TRUSTED_HOSTS='^bentley\.example\.com$,^app$'`. The same goes for an ingress health check that
sends the upstream address as `Host`.

**Liveness must not check dependencies.** If it did, a brief database blip would make the
orchestrator conclude every container was broken and restart the whole fleet, turning a
recoverable dependency failure into a full outage. Liveness means "do not restart me";
readiness means "I can serve right now".

Logs are JSON on stdout — the container is the log, nothing is written to disk, which is what
makes the read-only root filesystem possible. Every line carries the request id, which also
appears in the `problem+json` error body the user saw and in the audit row. That is the thread
to pull when someone reports a failure: ask for the request id.

In production Docker hands those lines to the host's **journald** (`compose.prod.yaml`,
ADR-0043), not to a per-container json file. That matters because `bin/install prod` recreates
the app container: with json-file its log, including the access log, was gone after every
deploy. The journal survives it:

```bash
docker logs bentley-app-1                      # current container only, as before
journalctl -t bentley-app-1 --since 2026-10-21 # every container that carried the name
journalctl -t bentley-app-1 -o cat | grep '"logger":"http.log.access'   # requests only
```

Retention is journald's (`journalctl --disk-usage`; default cap 10 % of the filesystem).
The access log's `client_ip` is the real client: the app's Caddy trusts the ingress on the
private compose network, and Symfony trusts `TRUSTED_PROXIES` for `X-Forwarded-For`, so
`security_event.ip_address` and the rate limiter see the same address.

Sentry is enabled in production with PII scrubbing. OpenTelemetry is compiled into the image
only when built with `WITH_OTEL=1`, and is inert unless `OTEL_PHP_AUTOLOAD_ENABLED=true`.

---

## Versions and releases

Every pull request merged into `main` gets a version tag, created by
`.github/workflows/release-tag.yml`. Nothing is tagged by hand, and nothing merged goes
untagged — an untagged commit on `main` is the state a rollback cannot name.

The size of the bump comes from a label on the pull request:

| Label | Effect | Use when |
|---|---|---|
| `release:major` | `v1.2.3` → `v2.0.0` | An operator has to do something for the deploy to work: a config change, a manual step, a break in the API |
| `release:minor` | `v1.2.3` → `v1.3.0` | New behaviour that needs nothing from anyone |
| `release:patch`, or no label | `v1.2.3` → `v1.2.4` | Fixes, dependencies, documentation |

Unlabelled means patch, deliberately: the common case needs no ceremony, and the two cases
that do are the ones somebody should have to think about. If several labels are set, the
largest wins — a `release:major` cannot be quietly downgraded by a later `release:patch`.

The first tag starts from `v0.0.0`, so the first merged pull request produces `v0.0.1`,
`v0.1.0` or `v1.0.0` depending on how it is labelled.

Tags are annotated and point at the pull request's merge commit, not at the branch head:
`main` may have moved on by the time the job runs, and the tag has to name the state that
pull request actually produced. Tags that are not bare `vMAJOR.MINOR.PATCH` — a `-rc1`, a
`nightly-*` — are ignored when working out the next version, so tagging something by hand
does not disturb the sequence.

The job runs one at a time (`concurrency: release-tag`). Two pull requests merged seconds
apart would otherwise read the same latest tag and compute the same next version.

**If tag protection is enabled** (see below), the rule must allow `github-actions[bot]` to
create tags, or the job fails at the push with a 403.

### Tags without an image

Only a tag that has an image can be deployed. Two do not, and neither will get one: building the
same commit later would publish different bytes under a version that already exists (ADR-0037).

| Tag | Why there is no image |
|---|---|
| `v0.1.6` | The cache export failed and took the push with it (ADR-0037) |
| `v0.1.10` | Set by hand on 2026-09-25 while the Actions quota was exhausted; only the workflow publishes |

`v0.1.7` to `v0.1.9` still serve the SPA wrongly: every deep link ends in a 404.
Deploy `v0.1.11` or later. Images up to `v0.1.10` are under `ghcr.io/edv-wagner/bentley-skeleton`,
from `v0.1.11` on under `ghcr.io/edv-wagner/bentley-skeleton`. To check that a tag has an image:

```bash
docker buildx imagetools inspect ghcr.io/edv-wagner/bentley-skeleton:<tag>
```

## Branch protection

Two repository rulesets, both enforced without bypass (ADR-0039). Their definitions live in
`.github/rulesets/`; after changing a file, apply it with
`gh api -X PUT repos/edv-wagner/bentley-skeleton/rulesets/<id> --input .github/rulesets/<file>.json`.

- **`main`**: pull requests only; no direct push, force-push or deletion. All 15 jobs of
  `architecture`, `ci-backend`, `ci-frontend`, `deploy-smoke`, `docs`, `e2e` and `security`
  are required, and the branch must be up to date. No review is required, and there is no
  `CODEOWNERS` file: with a single developer an author cannot approve their own PR.
- **`release tags`** (`v*`): tags cannot be moved or deleted. Creating them stays allowed, so
  the release job above can push.

On a documentation-only change (`docs/**`, `*.md`) the jobs of `ci-backend`, `ci-frontend`,
`e2e` and `deploy-smoke` skip themselves (`.github/workflows/scope.yml`); a skipped job counts
as passed. They skip only on an explicit "docs only" — if the scope job fails, they run.

Renaming a job means updating `main.json` in the same change — the old name stays required,
never reports, and blocks every pull request.

## Runbook: common failures

| Symptom | Likely cause | Check |
|---|---|---|
| `app` never becomes healthy | Migrations pending | `curl /health/ready` — the `migrations` check names the count |
| `migrate` or `app` exits with `Environment variable not found: "X"` after an upgrade | A key the new template names is missing from `backend/.env` (ADR-0041) | Compare with `backend/.env.example`; `bin/install prod --check` names every missing key |
| Every request fails with `Unsupported Connection: ""` | `LOCK_DSN` is empty — a `${…}` in an env_file that compose resolved to nothing | `docker compose … exec app printenv LOCK_DSN`; `compose.prod.yaml` must set it |
| `backend/.env` says one thing, the app does another | The container is not running on this file — an overlay from before ADR-0041, or no deploy since the edit | `docker compose … exec app printenv <KEY>`, then `bin/install prod` |
| 503 from every endpoint | Database unreachable | `/health/ready` `database` check; then `docker compose logs db` |
| Every request answers 400, the healthcheck is fine | `TRUSTED_HOSTS` does not match the host the ingress forwards (ADR-0043). Loopback is always allowed, so the container stays healthy while every real request is refused. `bin/install prod` asks for this after the deploy; it can happen after an edit made without a deploy, or for a caller that is not the ingress (a `/metrics` scraper sends `Host: app`) | `docker compose -f compose.yaml -f compose.prod.yaml exec app printenv TRUSTED_HOSTS` against the domain — the container, not `backend/.env`, which says nothing until `bin/install prod` has run. The pattern is a regex, dots escaped, no empty entry, and the name a scraper uses belongs in it |
| Everyone rate-limited at once | `TRUSTED_PROXIES` wrong, so every client looks like the load balancer | Compare the IP in an audit row against the real client; `security_event.ip_address` showing the ingress (`172.18.x`) for everyone is this |
| Users logged out unexpectedly | Refresh-token reuse detection fired | `security_event` for `refresh_token_reuse` — concurrent refreshes, or a genuinely stolen token |
| `permission denied for table security_event` | Something tried to UPDATE or DELETE an audit row | Working as designed (ADR-0012); find the caller |
| Stale dependencies after a rebuild in dev | The anonymous `/app/vendor` volume was reused | `make down && make up` (the `up` target passes `--renew-anon-volumes`) |
