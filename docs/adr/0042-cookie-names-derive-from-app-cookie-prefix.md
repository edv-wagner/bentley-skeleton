# 0042. Cookie names derive from app.cookie_prefix

- **Status:** accepted
- **Date:** 2026-12-09
- **Origin:** found and fixed in frische-doku, a project derived from this template (part of ADR-0059 there).
- **Deciders:** Sebastian Wagner

## Context

`AuthCookies` spelled the three auth cookie names out as constants, although
`app.cookie_prefix` existed for exactly this and was read by nothing. ADR-0031 recorded deriving
them from the parameter as follow-up work. The constants survived because `bin/new-project`
rewrote them by text substitution — and its substitution matched the project's short name only
as a whole word, so `bentley_at`, `bentley_rt` and `bentley_csrf` were never rewritten at all.
A project derived from this template kept the template's cookie names.

frische-doku, derived from this repository, found and fixed this; the fix comes back here.

## Decision

- The names derive from `app.cookie_prefix`: `__Host-<prefix>_at`, `<prefix>_rt` and
  `__Host-<prefix>_csrf`. `AuthCookies` is the only place that builds them, and every reader
  (the authenticator, the CSRF check, the session, refresh and logout controllers) asks it.
- The prefix is validated when the service is built: lower-case letters, digits, `_` and `-`,
  and no trailing newline. A cookie name the browser silently refuses would sign nobody in.
- The ADR-0031 rules are unchanged: `__Host-` on the two `Path=/` cookies, none on the refresh
  cookie scoped to `/api/v1/auth`.
- The SPA spells the CSRF name out once, in `frontend/src/api/cookies.ts`;
  `AuthenticationFlowTest` pins the literal names on the server side, so changing the prefix in
  one place and not the other fails a test.
- `bin/new-project` rewrites the short name also where it is followed by `_` (cookie names,
  database roles, metric names), not only as a whole word.

## Consequences

### Positive

- Changing the cookie prefix is a parameter and one SPA constant, not a dozen string literals.
- A derived project gets its own cookie names, so two projects on one host do not overwrite
  each other's sessions.

### Negative

- The SPA cannot read the prefix. Changing `app.cookie_prefix` means changing
  `frontend/src/api/cookies.ts` as well; `AuthenticationFlowTest` fails first and is the
  reminder, but it is two edits rather than one.
- Changing the prefix of a running deployment signs everybody out once: the server reads only
  the names it knows.

## Alternatives rejected and why

- **Keep the constants and fix only `bin/new-project`.** It would work for the next derived
  project and leave the parameter that already existed meaning nothing.
- **Let the SPA learn the cookie name at runtime**, from an endpoint or a build variable. An
  endpoint is one more request before the first write; a build variable is a second place to
  configure the same thing. One constant with a test that pins it is simpler.

## Reversal cost

**Low.** One class builds the names; going back to constants is a local change.

## Implemented by

- `backend/src/Api/Security/AuthCookies.php`, `backend/config/services.yaml`
- `frontend/src/api/cookies.ts`
- `bin/new-project`
