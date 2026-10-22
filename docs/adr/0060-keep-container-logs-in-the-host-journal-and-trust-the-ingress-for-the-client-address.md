# 0060. Keep container logs in the host journal and trust the ingress for the client address

- **Status:** proposed
- **Date:** 2026-10-22
- **Deciders:** Sebastian Wagner

## Context

After the PHP security release of 21.10.2026 (FD-112) the logs were checked for signs of an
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

## Decision

Production containers (`app`, `db`) log to the host's journald, tagged with the container name.
`framework.yaml` reads `TRUSTED_PROXIES` and trusts only `X-Forwarded-For`, and the app's
Caddy trusts private ranges for `client_ip`, reading the header strictly right to left.

## Consequences

### Positive

- A redeploy keeps the log: `journalctl -t bentley-app-1` shows every container that carried
  the name. `docker logs` keeps working, and so does `docker compose logs`.
- `security_event.ip_address`, the audit context and the rate limiter see the real client,
  and so does `client_ip` in the access log. The three agree, which makes them joinable.
- No server-side configuration change: the existing `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR`
  is right, because the app publishes no ports and only the ingress can connect.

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

## Alternatives rejected and why

- **Keep json-file and have `bin/install` save the log before recreating the container.**
  Covers deploys but not a manual `docker compose up` or a restart by hand, and puts log
  archiving into the installer, which already has enough to do.
- **A log volume written by the app.** The root filesystem is read-only on purpose; a
  writable log path, rotation and a collector are more moving parts than the host journal
  that already exists.
- **Trust Symfony's default header set (`for`, `port`, `proto`).** Trusting
  `X-Forwarded-Proto` flips `isSecure()` and the generated URLs. Worth its own change.
- **Also start reading `TRUSTED_HOSTS` now.** It is unread for the same reason, but the
  container healthcheck asks `http://127.0.0.1/…`, and the server allows only the domain:
  switching it on as is would make the app unhealthy on the next deploy. Done separately in
  FD-114: `framework.yaml` reads it and always allows `127.0.0.1` and `localhost`, so the
  internal callers keep working without each of them learning the domain.

## Reversal cost

Cheap. Put `driver: json-file` back in `compose.prod.yaml` and remove the two keys from
`framework.yaml` and the `servers` block from the Caddyfile. No data migration; the journal
entries simply age out.

## Implemented by

- `compose.prod.yaml` (`logging` of `app` and `db`)
- `backend/config/packages/framework.yaml` (`trusted_proxies`, `trusted_headers`)
- `docker/frankenphp/Caddyfile` (`servers { trusted_proxies … }`)
- `backend/tests/Functional/Platform/ClientIpBehindIngressTest.php`
- `docs/OPERATIONS.md` (Observability)
