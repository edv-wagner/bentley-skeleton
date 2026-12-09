# 0043. Keep container logs in the host journal and trust the ingress for the client address

- **Status:** proposed
- **Date:** 2026-10-22
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0060 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

After the PHP security release of 21.10.2026 the logs were checked for signs of an
attack. For the time before the deploy that was impossible, for two reasons.

**The log did not survive the deploy.** The app writes its access log and application log as
JSON to stdout (`docker/frankenphp/Caddyfile`). `compose.prod.yaml` stored that with Docker's
`json-file` driver, which keeps one file per container. `bin/install prod` recreates the app
container, so every deploy deleted the log of everything before it. The shared ingress Caddy
on the host writes no access log at all.

**Nobody knew the client's address.** Every request reaches the app from the ingress, and
`security_event.ip_address` held `172.18.0.4`, the ingress, for every row. `backend/.env`
has always set `TRUSTED_PROXIES`, but `framework.yaml` never named it, and Symfony's default
reads `SYMFONY_TRUSTED_PROXIES`, so the value was read by nothing. Besides the useless audit,
the IP-keyed rate limiter put every anonymous caller into the same bucket: one client spending
the login budget locked out everyone. The app's Caddy logged the ingress as `client_ip` too.

**Nobody checked the Host header either.** `backend/.env` has always carried `TRUSTED_HOSTS`,
and for the same reason it was read by nothing: `Host: evil.example` reached the controllers
and came back 401. A forged Host is how a link the app builds ends up pointing at someone
else's server, and how a shared cache gets poisoned.

## Decision

Production containers (`app`, `db`) log to the host's journald, tagged with the container name.
`framework.yaml` reads `TRUSTED_PROXIES` and trusts only `X-Forwarded-For`, and the app's
Caddy trusts private ranges for `client_ip`, reading the header strictly right to left.

`framework.yaml` also reads `TRUSTED_HOSTS`: a request whose Host matches none of the
patterns is answered with 400 before any controller runs. `127.0.0.1` and `localhost` are
appended to the operator's patterns and always allowed, because the container healthcheck,
`bin/install`, the deploy smoke and the verify script ask the container on loopback while the
production value names only the domain. Loopback proves nothing about the domain, so
`bin/install prod` also asks the running application, after the deploy, whether the host of
`DEFAULT_URI` gets through and a made-up name is refused. It looks for an open or empty-entry
value before the deploy.

## Consequences

### Positive

- A redeploy keeps the log: `journalctl -t bentley-app-1` shows every container that carried
  the name. `docker logs` keeps working, and so does `docker compose logs`.
- `security_event.ip_address`, the audit context and the rate limiter see the real client,
  and so does `client_ip` in the access log. The three agree, which makes them joinable.
- No server-side configuration change: the existing `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR`
  is right, because the app publishes no ports and only the ingress can connect.
- A forged `Host` is refused before routing, so it cannot reach a link PHP builds or a cache
  key. `X-Forwarded-Host` stays untrusted, as it was.

### Negative

- Retention is now journald's, shared with the host's own logs (default cap 10 % of the
  filesystem), not a per-container 50 MB. A noisy app can push out older host entries.
- journald rate-limits per service. Under a flood, lines can be dropped, and the journal says
  so (`Suppressed N messages`). json-file never dropped, it rotated.
- The deploy that introduces this loses the json-file log one last time; the rollout note
  says to save it first.
- `REMOTE_ADDR` as a trusted proxy means "whoever connected". That is only safe while the app
  publishes no ports in production. A future topology where clients reach the app directly
  must narrow `TRUSTED_PROXIES` to the ingress, or every client can choose its address.
- Loopback is allowed from any client that can reach the container: `Host: localhost` passes the
  check. That is harmless only while the app publishes no ports and the ingress forwards only
  the real domain.
- The check covers what PHP serves. The SPA and its assets come from Caddy and never reach it.
- A caller that reaches the container by another name gets 400 until it sends the domain as its
  `Host` or its name is in `TRUSTED_HOSTS`: a metrics scraper on the compose bridge (`Host: app`),
  an ingress health check that sends the upstream address, `[::1]`, a domain written with a
  trailing dot. docs/OPERATIONS.md says so under Observability and in the runbook.
- The check fails open. An empty entry (an unset `TRUSTED_HOSTS`, a stray comma) compiles to a
  pattern that matches every host. That is Symfony's own default, and development relies on the
  open template value, so the configuration does not forbid it. `bin/install` looks for the
  spellings it can read in the text and then asks the running application.
- A pattern that locks the real domain out is found after the new container is live, not
  before: the question needs a running server. The deploy then fails loudly instead of
  succeeding silently, and `bin/install prod` can be run again once the value is fixed.

## Alternatives rejected and why

- **Keep json-file and have `bin/install` save the log before recreating the container.**
  Covers deploys but not a manual `docker compose up` or a restart by hand, and puts log
  archiving into the installer, which already has enough to do.
- **A log volume written by the app.** The root filesystem is read-only on purpose; a
  writable log path, rotation and a collector are more moving parts than the host journal
  that already exists.
- **Trust Symfony's default header set (`for`, `port`, `proto`).** Trusting
  `X-Forwarded-Proto` flips `isSecure()` and the generated URLs. Worth its own change.
- **Read `TRUSTED_HOSTS` as the operator wrote it, without the loopback entries.** The container
  healthcheck asks `http://127.0.0.1/…`, and production's value allows only the domain:
  switching it on as is would make the app unhealthy on the next deploy and abort it.
- **Make every internal caller send the domain as `Host`.** The healthchecks, `bin/install`, the
  smoke and the verify script would each have to learn the domain, and the one that forgets
  fails only after a deploy. Two loopback patterns in one place cost less, and the names they
  allow are no use to an attacker.
- **Exempt the health endpoints from the check.** A path-based exemption is a hole in a check
  meant to have none, and loopback by name opens nothing an exemption by path would not.
- **Trust `X-Forwarded-Host` as the real host.** For the reason `X-Forwarded-Proto` is not
  trusted above: the header lets the client choose it.
- **Drop empty entries so the list cannot fail open.** Symfony has no env processor that
  removes an empty entry from a composite string, and the template's development value would
  have to change. Checked from outside in `bin/install` instead.

## Reversal cost

Cheap. Put `driver: json-file` back in `compose.prod.yaml` and remove the three keys from
`framework.yaml` (`trusted_proxies`, `trusted_headers`, `trusted_hosts`) and the `servers`
block from the Caddyfile. No data migration; the journal entries simply age out. Removing
`trusted_hosts` goes back to accepting every Host, with no client contract to break;
`prod_check_trusted_hosts` in `bin/install` must go with it, or it refuses every production
deploy.

## Implemented by

- `compose.prod.yaml` (`logging` of `app` and `db`)
- `backend/config/packages/framework.yaml` (`trusted_proxies`, `trusted_headers`, `trusted_hosts`)
- `docker/frankenphp/Caddyfile` (`servers { trusted_proxies … }`)
- `backend/tests/Functional/Platform/ClientIpBehindIngressTest.php`
- `backend/tests/Functional/Platform/TrustedHostsTest.php`, `backend/.env.test`
- `bin/install` (`prod_check_config`, `prod_check_trusted_hosts`), `backend/.env.example`
- `.github/workflows/deploy-smoke.yml` (the host steps)
- `docs/OPERATIONS.md` (Configuration, Observability, Runbook)
