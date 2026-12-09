# 0041. Production configuration reaches the container at runtime and the image carries no .env

- **Status:** accepted
- **Date:** 2026-10-02
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0056 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

`docs/OPERATIONS.md` told the operator to write the production settings into `backend/.env`,
and `bin/install prod` checked that file before every deploy. On the production server it was
correct: HSTS on, `CORS_ALLOW_ORIGIN`, `TRUSTED_HOSTS` and `DEFAULT_URI` on the real domain.

The container never read it. `compose.prod.yaml` removes the development source mount
(`volumes: !reset []`) and had no `env_file`, so Symfony's Dotenv loaded `/app/.env` — the file
`COPY backend/ /app/` had put into the image at build time. In the release pipeline that file
came from `bin/generate-env --placeholder`: the template, development defaults included. The
security audit of 2026-09-30 read it back on the server with `debug:dotenv`: HSTS off and absent
from every response, `TRUSTED_HOSTS='^.*$'`, CORS on localhost, `DEFAULT_URI=http://localhost`.
The installer meanwhile reported "backend/.env looks like a production configuration" — a check
of a file that had no effect.

The deploy-smoke rehearsal (ADR-0036) was green throughout, and could not have been anything
else: it built the image first, edited `backend/.env` afterwards and let the installer check
the edited file. It rehearsed precisely the gap.

Two properties of the stack decide what a fix has to look like. Both were established by
experiment against a production image, not assumed:

- **A real environment variable beats the `.env` file.** Dotenv never overrides one, and the
  warmed container cache resolves `%env()%` at runtime, so none of the affected settings is
  baked into the build. Getting the values into the container's environment is enough.
- **Compose is not Symfony.** In an `env_file`, compose resolves `${VAR}` when it starts the
  container, against the service's `environment:` block and the shell — never against a later
  line of the same file. The template's `LOCK_DSN=${REDIS_URL}` came out empty in a service
  without `REDIS_URL`, and every request failed on `Unsupported Connection: ""`. And `!reset` on
  an `environment:` key removes only the value from the other compose file, not one an
  `env_file` supplies.

A third property was found while rehearsing this decision, and it shapes the installer: `compose
up` replaces the `app` container **before** `migrate` has run. The `depends_on` condition only
delays the new container's start. When `migrate` failed on a missing variable, the old app was
already gone and the new one sat in `Created` — an outage, not a failed deploy.

## Decision

The deployment's `backend/.env` reaches `app` and `migrate` as environment variables through
`env_file` in `compose.prod.yaml`, and it is the only source of the non-secret settings: the
image carries no `.env`.

- `.dockerignore` excludes `backend/.env`. The build warms its cache from the committed
  `.env.example`, copied in and removed again within one `RUN`, so no layer holds it.
- The image ships `/app/.env.local.php` returning an empty array, which makes Dotenv skip the
  `.env` files altogether. A variable the deployment did not set fails the boot with
  `Environment variable not found`; it does not fall back to a development default.
- What compose would resolve differently from Symfony is set in the overlay itself (`REDIS_URL`,
  `LOCK_DSN`), and `DATABASE_URL` is emptied there rather than reset. The overlay's
  `environment:` wins over the env_file, which keeps topology and secret paths out of the
  operator's file. Secrets stay in files (ADR-0038).
- `bin/install prod` checks what the application sees, not the file. Before anything is
  replaced, a throwaway container of the new image (`compose run`) runs
  `lint:container --resolve-env-vars` — every variable the configuration names must exist and
  have the right type, and `--yes` does not override this, because of the ordering above — and
  then reads the security-relevant values back. After `compose up` the same values are read
  from the running container. Of the file it checks only what the file alone can tell: that
  every template key is present and that the secret slots are empty.
- HSTS gets a configurable `max-age` (`SECURITY_HSTS_MAX_AGE`) and loses `preload`. A
  configuration that finally takes effect switches HSTS on for the first time, and that has to
  be possible in steps.

## Consequences

### Positive

- The file the operator edits is the file the application runs on, and
  `docker compose exec app printenv` shows it.
- A forgotten or mistyped key is loud and early: the throwaway container fails on it in about a
  second, before `compose up` touches the running app.
- The rehearsal asserts the property itself — values read back from the container, HSTS on a
  real response, a refusal before the switch — instead of the contents of a file.
- No `.env` exists in a published image at all, placeholder or otherwise, and a local
  `docker build` can no longer bake a developer's real secrets into one. `generate-env
  --placeholder` and the three workflow steps that called it are gone.
- Compose recreates the containers when a value changes, so `bin/install prod` after an edit is
  the whole procedure.

### Negative

- Compose parses the file, not Symfony. `${…}` and `$(…)` behave differently or not at all. The
  template and `OPERATIONS.md` say so, and the installer reads effective values precisely
  because the file may not mean what it looks like.
- The non-secret settings are now in the container environment and therefore in
  `docker inspect`. That is acceptable for them, and it is why the installer refuses a filled
  secret slot.
- An upgrade that adds a variable needs the operator to add it to `backend/.env`, every time.
  The installer names the missing keys, but it is a manual step a baked-in default used to hide.
  In development, where `generate-env` never rewrites an existing file, a new variable needs an
  `env()` default parameter so existing checkouts keep booting; `SECURITY_HSTS_MAX_AGE` has one.
- An image from this version needs the overlay from this version: under an older
  `compose.prod.yaml` it has no configuration, and `migrate` fails. Checkout first, image
  second. The reverse combination works.
- The switch is invisible from outside. `debug:dotenv` reports no file loaded, which is correct
  and surprising to anyone who expects Symfony's usual behaviour.
- The ordering problem is only fenced, not solved. A deployment that bypasses `bin/install`, or
  a migration that fails for any other reason, still takes the app down. That was true before
  this record and is outside it.

## Alternatives rejected and why

- **Keep the image's `.env` and let the env_file override it.** One line in the overlay, and it
  fixes the symptom. But every key the deployment does not set is then still decided by
  whoever built the image — the exact failure this record is about, only for fewer keys. A
  variable added in a later release would silently run on its development default.
- **Explicit `environment:` entries in the overlay, filled with `${VAR:?}` from `./.env`.** A
  strict allowlist, but it means a second configuration file next to the `./.env` that
  `bin/install` rewrites on every run, and a compose change for every new setting. The operator
  would maintain two files that can disagree without anyone noticing.
- **Bind-mount `backend/.env` read-only onto `/app/.env`.** Symfony would parse it exactly as in
  development. But compose does not see a change to a mounted file, so editing it would not
  recreate the container. FrankenPHP also runs PHP in classic mode here and re-reads the file on
  every request: a half-saved edit would be live, and an editor that replaces the inode would
  leave the container on the old one.
- **`composer dump-env prod`.** Symfony's documented production path, which compiles the values
  into `.env.local.php` at build time. Here it would compile them into the published image —
  the problem, not the cure. The empty `.env.local.php` this record uses is that mechanism with
  nothing in it.
- **Check the effective values only after `compose up`.** Simpler, and too late: a container
  running on development defaults would already be serving.

## Reversal cost

Cheap to moderate. Putting a `.env` back into the image is the `.dockerignore` line, the `RUN`
in the Dockerfile and a generation step in three workflows; the env_file can stay, because a
real environment variable still wins over a baked-in file. What would be lost is the boot
failure on a missing key, which is the point of this record.

## Implemented by

- `compose.prod.yaml` — `env_file` on `app` and `migrate`; `REDIS_URL`, `LOCK_DSN` and
  `DATABASE_URL` set in the overlay
- `docker/frankenphp/Dockerfile` — the warmup from the template and `.env.local.php`; the dev
  stage removes it again
- `.dockerignore` — `backend/.env`
- `bin/install` — `prod_effective_config`, `prod_check_config` and the file checks in
  `install_prod`
- `backend/src/Api/Listener/SecurityHeadersSubscriber.php` — `SECURITY_HSTS_MAX_AGE`, no `preload`
- `.github/workflows/deploy-smoke.yml` — the read-back assertions and the refusal probe
- `docs/OPERATIONS.md` — "Configuration: backend/.env" and "HSTS: roll it out in steps"
- Related: ADR-0028 (the template), ADR-0036 (the rehearsal), ADR-0038 (secrets from files)
