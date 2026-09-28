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
all (ADR-0050).

`docker/postgres/app-grants.sql` runs after every migration: a blanket DML grant on every
table, then the append-only exception on `security_event` and the read-only exception on
`doctrine_migration_versions`, then assertions that both exceptions held. Add an audit-like
table and add it to that exception list — the assertion is what tells you if you forget.

---

## First install

```bash
git clone git@github.com:blackburn2601/bentley-skeleton.git && cd bentley-skeleton
cp backend/.env.example backend/.env    # then set the production values, listed below
./bin/install prod --init --version v1.2.3 --admin <your-username>
```

`--init` is what permits the script to mint secrets. Every later deploy runs without it, so a
routine deploy cannot re-roll a key and log everyone out. It prints the administrator's
temporary password once; there is no way to ask for it again.

Beyond the template's defaults, `backend/.env` must set `APP_ENV=prod`,
`SECURITY_HSTS_ENABLED=1`, a real `CORS_ALLOW_ORIGIN`, `TRUSTED_HOSTS`, `TRUSTED_PROXIES`,
`DEFAULT_URI` and `METRICS_ALLOWED_CIDRS`. The installer names each one it still finds at a
development default and refuses until they are fixed; `--yes` overrides it.

`docker/secrets/` is then the directory to back up. Losing `jwt_private_key` signs everyone
out; losing `totp_secret_key` makes every enrolled second factor and the stored recognition
API key unreadable, with no way back (ADR-0029, ADR-0050).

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

## Roll back

The previous digest is in `.deploy-history`, recorded at the only moment anybody knows it —
the deploy that replaced it. `bin/install prod` prints the rollback line when it finishes:

```bash
./bin/install prod --image ghcr.io/blackburn2601/bentley-skeleton@sha256:<previous-digest>
```

This rolls back **code only**. Rolling a migration back is a separate, deliberate act
(`doctrine:migrations:migrate prev`) and is only safe if that migration was reversible —
which CI proves for every migration by running it up and then down on a scratch database.

If a migration is *not* safely reversible, the honest answer is roll forward with a fix.

## Backup and restore

```bash
docker compose -f compose.yaml -f compose.prod.yaml --profile backup run --rm pg-backup
```

**Practise the restore.** An untested backup is a hope, not a backup:

```bash
createdb -T template0 bentley_restore_test
pg_restore --dbname=bentley_restore_test --clean --if-exists ./backups/bentley-<stamp>.dump
psql -d bentley_restore_test -c 'SELECT count(*) FROM "user";'
```

Do this on a schedule, not after an incident. Restore-time surprises — a missing extension, a
role that does not exist on the target, an ownership mismatch — are all discoverable in
advance and none of them are discoverable from the dump alone.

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

**Liveness must not check dependencies.** If it did, a brief database blip would make the
orchestrator conclude every container was broken and restart the whole fleet, turning a
recoverable dependency failure into a full outage. Liveness means "do not restart me";
readiness means "I can serve right now".

Logs are JSON on stdout — the container is the log, nothing is written to disk, which is what
makes the read-only root filesystem possible. Every line carries the request id, which also
appears in the `problem+json` error body the user saw and in the audit row. That is the thread
to pull when someone reports a failure: ask for the request id.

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
same commit later would publish different bytes under a version that already exists (ADR-0049).

| Tag | Why there is no image |
|---|---|
| `v0.1.6` | The cache export failed and took the push with it (ADR-0049) |
| `v0.1.10` | Set by hand on 2026-09-25 while the Actions quota was exhausted; only the workflow publishes |

`v0.1.7` to `v0.1.9` still serve the SPA wrongly: every deep link ends in a 404.
Deploy `v0.1.11` or later. Images up to `v0.1.10` are under `ghcr.io/blackburn2601/bentley-skeleton`,
from `v0.1.11` on under `ghcr.io/edv-wagner/bentley-skeleton`. To check that a tag has an image:

```bash
docker buildx imagetools inspect ghcr.io/edv-wagner/bentley-skeleton:<tag>
```

## Branch protection

Two repository rulesets, both enforced without bypass (ADR-0052). Their definitions live in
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
| 503 from every endpoint | Database unreachable | `/health/ready` `database` check; then `docker compose logs db` |
| Everyone rate-limited at once | `TRUSTED_PROXIES` wrong, so every client looks like the load balancer | Compare the IP in an audit row against the real client |
| Users logged out unexpectedly | Refresh-token reuse detection fired | `security_event` for `refresh_token_reuse` — concurrent refreshes, or a genuinely stolen token |
| `permission denied for table security_event` | Something tried to UPDATE or DELETE an audit row | Working as designed (ADR-0012); find the caller |
| Stale dependencies after a rebuild in dev | The anonymous `/app/vendor` volume was reused | `make down && make up` (the `up` target passes `--renew-anon-volumes`) |
