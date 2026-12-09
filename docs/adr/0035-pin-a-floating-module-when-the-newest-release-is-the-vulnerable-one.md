# 0035. Pin a floating module when the newest release is the vulnerable one

- **Status:** accepted
- **Date:** 2026-09-23
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0047 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

ADR-0032 rebuilds the FrankenPHP binary with its advisory-carrying Go modules at `@latest`,
so that "a rebuild closes tomorrow's advisory in x/crypto or grpc with nobody editing a file".
That rests on an assumption it never states: that the newest release is the fixed one.

On 2026-09-23 the nightly scan went red on `CVE-2026-84445` / `GO-2026-6443` (HIGH) in
`google.golang.org/grpc`, and the assumption was exactly what failed:

- Upstream backported the fix into **v1.82.2 and v1.83.2** — the older lines — and into an
  unreleased commit on master (`1.85.0-dev.0.20260825072537-93e31b48545e`).
- **v1.84.0**, cut 2026-09-17, does not carry it. `@latest` resolves there.

The image had been clean the day before. The binary in the running dev container carried
grpc **v1.83.2**; the nightly rebuild floated it *forward* into the vulnerability. The
mechanism meant to close advisories opened one, and every subsequent rebuild would reopen it.

What the advisory actually describes matters for judging the risk, not for the decision:
servers created with `xds.NewGRPCServer()` panic on a request carrying neither `:authority`
nor `Host` (affected symbols `internal/xds/server.RouteAndProcess` and
`internal/transport.http2Server.HandleStreams`). This image runs no xDS server — grpc is here
because the OpenTelemetry OTLP exporters use it as a *client*. So the practical exposure is
approximately nil, which is an argument for not panicking, and not an argument for shipping it.

## Decision

A module named in `GO_MODULE_UPGRADES` may be pinned to a specific patched release when
`@latest` is itself affected. `google.golang.org/grpc` is pinned to `v1.83.2`.

Because a pin that outlives its reason is worse than no pin — it holds the build on an old
release line and nothing goes red about it — the condition for removing it is checked rather
than remembered. A `grpc-pin` job in the security workflow resolves the newest grpc release
from the Go module proxy, asks OSV whether that version is affected, and **fails once it is
not**, naming the edit to make.

## Consequences

### Positive

- The image scans clean again, with an empty `.trivyignore`. ADR-0032's central claim — the
  scan's answer to "are we current?" is "yes", not "yes apart from these, for reasons written
  down somewhere" — survives.
- The pinned version is not a guess. It is the version this image shipped until the day the
  float moved it, so "does the server still work on it?" was answered by it having worked.
- Removing the pin is a build failure with instructions, not a calendar reminder.

### Negative

- The build sits on the 1.83 line and does not get whatever else lands in 1.84+. That is the
  real cost, and it is why the removal check exists rather than a comment asking nicely.
- If a future advisory affects v1.83.2 and is fixed only in 1.84+, the pin becomes the problem.
  That case is visible: the image scan goes red on the pinned version, which is the same signal
  that started this.
- ADR-0032's rule now has an exception, so "the modules float" is no longer the whole truth.
  The Dockerfile says so at the pin, and this is the record of why.
- The `grpc-pin` job depends on two external services (the Go proxy and OSV). A network
  failure fails the job rather than passing it silently — noisy in the right direction.

## Alternatives rejected and why

- **Leave `@latest` and accept the finding in `.trivyignore` with an expiry.** The exposure
  argument is sound (no xDS server), but this is precisely the arrangement ADR-0032 was written
  to end: a list that only grows, each entry needing re-reading, with the scan no longer able
  to say "clean" on its own.
- **Take the fix from master (`1.85.0-dev.0.20260825072537-…`).** Unreleased code in the
  server that terminates every production request, to close a vulnerability in a code path we
  do not execute. Stability outranks a finding that is not reachable.
- **Pin to v1.82.2.** Also patched, and further behind with nothing to gain: v1.83.2 is the
  newest release that carries the fix, and it is the one already proven here.
- **Stop floating the modules entirely and pin all three.** Throws away what ADR-0032 bought —
  x/crypto and kin-openapi advisories still close by rebuilding — to solve a problem only grpc
  has.
- **Drop OpenTelemetry so grpc leaves the binary.** Removes a capability the project wants for
  a transitive dependency's sake, and grpc would likely return through another path.

## Reversal cost

Cheap, and it is what removing the pin looks like: set `google.golang.org/grpc@latest` in
`docker/frankenphp/Dockerfile`, delete the `grpc-pin` job, note it here.

## Implemented by

- `docker/frankenphp/Dockerfile` — the pin and the reason at the point of use
- `.github/workflows/security.yml` — the `grpc-pin` job that fails when the pin is obsolete
- ADR-0032 — the floating-module strategy this is an exception to

## Update 2026-10-11: the grpc pin is gone

The `grpc-pin` job did what it was written for and failed: OSV reports nothing for
`google.golang.org/grpc` v1.84.0, the newest release, so the pin to v1.83.2 had done its job.
grpc floats with the other modules again (`@latest` in `GO_MODULE_UPGRADES`) and the job is
deleted, as the reversal cost above describes. Its name, `grpc pin still needed`, comes out of
the required checks in `.github/rulesets/main.json` and the live ruleset with it (ADR-0039): a
required check whose job no longer exists never reports, and blocks every pull request. The
first push of this change missed that, and PR #21 sat waiting on it.

The rule of this ADR stays: a module is pinned again, with its own removal check, the next time
its newest release is the vulnerable one.  plans that check for every floating module
rather than one.

