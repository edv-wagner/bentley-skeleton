# 0050. Lockouts and rate limits count per account and source, with looser ceilings per account

- **Status:** accepted (item 3, `login_ip`, amended by ADR-0051: it counts only failed sign-ins; the missing retention and the administrator's view of source locks are done in ADR-0054)
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0008 (the login limiter is one bucket per address and username, and no other limit
backs it), ADR-0011 (the failed-login counter and the lock it drives are per account), ADR-0026
(the second-factor limits are per account) and ADR-0030 (the fixed-window limiters; the new ones
follow it). Also records three smaller changes made with it: the TOTP tolerance, the order of the
status check on refresh, and the atomic bump of `acl_version` (ADR-0049, "Not covered"). Finding IDs
below refer to the security review this change answers.

## Context

A credential-guessing defence has two jobs that pull in opposite directions. It must make guessing
uneconomic, and it must not hand the attacker a way to keep the owner out. The code did the first
and failed the second, in three places that share one cause: what a limit counts decides who it
stops, and each of these counted something an attacker could fill on someone else's behalf.

- **The lock was per account** (F-06200b0c46). Five wrong passwords locked the account for everyone,
  the correct password included, and each further failure after the lock expired doubled it up to
  an hour. Anyone who knew a username could send about one request an hour and keep an
  administrator out indefinitely, from anywhere. No limiter helped: the login limiter keyed on
  address and username allows far more than that.
- **The login limiter was one bucket per address AND username** (F-f380e4ecae). Every new username
  from one address got an empty bucket, so one host could try a few common passwords against the
  whole user list; every new address for one username got one too, so a rotating attacker was never
  stopped. The comments claimed the combined key closed both attacks. It closes neither.
- **The second-factor limiters were per account** (X-4420ce541d). The attempts of whoever held the
  password, from any address, used the budget the owner needed to type their code. The comment on
  the policy said it was keyed on address and payload; the attribute said `user`.
- **The personal-data endpoints had no limit at all** (F-5dac8251a6). An export writes an audit row
  and reads up to a thousand more on every call.

## Decision

**Count per account and source, and add a looser ceiling per account that no single source can
reach.** A bucket that one party can fill is a bucket that party can use against everyone else; the
fix is to make the tight limits private to a source and the shared limits too large for one source.

**1. The sign-in lock is per account and source address.** Five failures from one source lock that
source out of that account, doubling from a minute to an hour as before (ADR-0011's numbers are
unchanged). The source is the client address; an IPv6 address is represented by its /64, an IPv4
mapped one by its IPv4 address, and an address that is missing or not an address is one shared source.
The table `login_failure` holds a row per account and source, keyed by a SHA-256 digest of the source
so that it is not a second list of the addresses people sign in from. A success from a source clears
that source's row. A guesser who knows only the username therefore locks only their own address.

**2. A ceiling per account for guessing spread over many sources.** `user.failure_window_count`
counts failures in the hour that began at `user.failure_window_started_at`, moved in the same
statement as the existing `failed_login_count`. The fiftieth failure in a window locks the account
for every address until the hour is over; the count then starts again. A single source cannot reach
fifty: its own lock stops it at about ten an hour (five, then 1, 2, 4, 8, 16 and 32 minutes). Reaching
it takes many sources, which is the case it is for. This lock is the existing `user.locked_until`,
so the administrator's view, the metric `bentley_accounts_locked` and the refusal path keep their
meaning ("locked for everyone"); source locks are a new gauge, `bentley_sign_in_sources_locked`.

Both counts are moved by the database in one statement each (`INSERT ... ON CONFLICT DO UPDATE ...
RETURNING`, `UPDATE ... RETURNING`), so the atomicity of ADR-0049 holds for the new counter too.

**3. Three limits on a login** (`#[RateLimit]` is now repeatable; a request is refused when any
of its limits refuses, and the first refusal ends the check so that a request already turned away does
not spend the others):

| policy | counts | limit | stops |
|---|---|---|---|
| `login` | address + username | 5 / 15 min | one address guessing one account; unchanged |
| `login_ip` | address | 30 / 15 min | one host spraying a few passwords over many usernames |
| `login_account` | username (trimmed, lower case) | 200 / hour | the volume of attempts on one account from many addresses |

`login_account` is deliberately larger than anything one address can send (120 an hour, 150 at
worst across window edges), so one address cannot use it to keep the owner out. What it bounds is
requests, not failures: the failures are bounded by the ceiling above.

**4. Second-factor codes** (`totp_verify`, `recovery_verify`) are keyed on account AND address, 5 /
15 min as before, so the owner's budget is not the attacker's. A new `mfa_verify_account` (50 / hour,
per account, shared by both endpoints) bounds codes guessed from many addresses; the per-address
limits stop a single address at 20 an hour, so it cannot fill it.

**5. Personal data.** `gdpr_export` and `account_erase`, 5 / hour per signed-in user. A person needs
either a handful of times in a lifetime.

All new limiters are `fixed_window`, for the reason in ADR-0030: the countdown a client is told is
the real one.

**6. Smaller changes in the same wave.**

- **TOTP tolerance is one 30-second step either side** (the previous, current and next step), where
  it was one second (the library's leeway is in seconds, and the comment in `OtpTotp` claimed
  otherwise; ADR-0049 recorded the gap). A phone whose clock is twenty seconds out now works. The
  wider window is safe because a code is accepted once: the step of the last accepted code is
  recorded, and a code for a step at or before it is refused (ADR-0049, item 4). Three valid codes
  at a time raise the chance that a random guess is right from 1 in a million to 3 in a million per
  attempt, against 5 attempts per address per 15 minutes and 50 per account per hour.
- **`RefreshSessionService` refused an account that may not sign in only after rotating the
  token**, leaving a consumed token and a live successor behind a refusal. The check now runs in the
  rotation, under the account lock and before the token is consumed.
- **`acl_version` is bumped by `UPDATE ... SET acl_version = acl_version + 1 ... RETURNING`**,
  so concurrent bumps each count (ADR-0049, "Not covered"). The provider's per-request memo is set
  from the returned value, and a managed copy of the user is refreshed, so `versionFor` never builds a
  cache key from a stale version.

**7. Not changed, and why.** The pending MFA challenge (ADR-0049, "Not covered"): every case that
could be reproduced is refused by the revocation marker of ADR-0048 (an administrator's reset,
the owner's own password change, sign out everywhere, suspension, an administrator's session
revocation and factor reset), and tests now hold each of them. The one that is not is a challenge
issued in the same whole second as the owner's own password change, which ADR-0048 accepts for the
session that change re-issues; closing it for challenges alone would refuse a person who signs in the
second after changing their password. It needs the second factor as well as the old password.

## Consequences

### Positive

- Knowing a username is no longer enough to keep its owner out. The owner signs in from an address
  that has not failed, whatever anyone else is doing.
- Spraying from one address and guessing from many are each bounded by a limit that exists for
  them, and the second-factor budget of the owner is no longer the attacker's.
- The personal-data endpoints cannot be used to flood the audit log.

### Negative

- **Shared addresses share a fate.** Behind one NAT or proxy, a guesser who fails five times locks
  the address for everyone on it, the owner included, for a minute and then longer. This is the
  price of counting by address, and it is the same price the address+username login limiter has
  always charged. Behind a misconfigured `TRUSTED_PROXIES` (ADR-0043) every client is one address,
  and these limits become one global limit: check that first.
- **The ceiling can still be turned against the owner, by an attacker with many addresses.** Fifty
  failures an hour from at least ten addresses lock the account for everyone until the hour is out.
  That is what a ceiling for distributed guessing means; the alternative is no bound on it. The
  attacker needs a botnet or a proxy pool where before they needed a laptop, and the lock is at most
  an hour, which is also how long it takes to guess fifty times.
- **IPv6 is counted by /64.** A tenant that shares a /64 (some hosting, some mobile networks) shares
  a count. A client with a /48 or larger spreads over 65,536 sources and relies on the ceiling.
- **The administrator's view shows only the account-wide lock.** A source lock is visible in the
  security events (`AccountLocked` with `scope: source`) and in the new gauge, not on the user's
  page.
- **`login_failure` has no cleanup.** A row exists per account and source that has failed since the
  last success from that source. It is deleted with the account, and cleared by the owner's success
  from that source; rows of sources that never succeed stay. They are small and bounded by the
  limits above; a retention job is a follow-up.
- **The tolerance widens the window of a stolen code** from about a second to up to 90 seconds,
  within which it is still accepted once.
- The 429s of a login now carry the `Retry-After` of whichever limit refused, which may be the
  address bucket rather than the one the client has been watching.

## Alternatives rejected and why

- **Keep the per-account lock and document the risk (the review's option B).** The attack costs one
  request an hour and its target is the administrator. Documenting that would be documenting a
  denial of service that the code comments already claimed was bounded.
- **A device cookie instead of the address.** It identifies the owner's browser rather than a
  network, so it survives NAT and a roaming phone; but an attacker simply does not send it, and the
  lock then falls on whoever has none, which is the owner on a new device. It also needs a new
  cookie, with its own revocation and CSRF story. The address is already trusted by the limiters.
- **Let a correct password through a lock whose cause is unknown sources.** It makes the lock leak
  the answer: a correct guess becomes distinguishable from a wrong one while locked, so guessing
  continues at full speed under a lock that is supposed to stop it.
- **Count successes against the ceiling or reset it on a success.** A success can only come from
  someone who knows the password, who then needs no guessing. The ceiling is measured in failures
  and is the only count that is not cleared by a success from another source.
- **One Symfony limiter for the lock** (`login_failures`, keyed on account and address, consumed
  on failure). It would need the controller to consume after the service has decided, which puts
  logic in the controller (INV-07), or an HTTP-free port for the limiter in the Application layer;
  and it would hold the lock in Redis, where the existing lock, the administrator's view and the
  audit trail are in the database. The lock lives where the counter does.
- **A rate limit on the username alone at the tight limit.** It would be the per-account lock
  again, one layer up: an attacker fills it from one address and the owner is refused with a 429.
  The username bucket exists, loose, to bound volume, and cannot be filled by one address.
- **A failures-only ceiling for the second factor**, counted in the service as for passwords. It
  would need the recovery path to return its refusal out of its transaction (as the TOTP path does)
  so the count survives the rollback, and the code spent by one request to be counted by another.
  The request-level ceiling (`mfa_verify_account`) bounds the same guessing, and a person who signs
  in does not make fifty verify requests an hour. It counts every attempt, not only failed ones.
- **Widening the TOTP window to two steps.** Covers a phone that is a minute out; those exist, but
  the cost of each step is another valid code at any moment, and authenticator apps sync their
  clocks from the network.
- **`SELECT ... FOR UPDATE` on the user for the bump of `acl_version`.** Serialises every grant
  change of one user behind a row lock for a counter that needs only to move. One statement that
  adds one needs none.

## Reversal cost

**Cheap to moderate.** The limiters are configuration and attributes; deleting `login_ip`,
`login_account` and `mfa_verify_account` and restoring the old `keyedBy` values reverts items 3 to
5 with no data change. Reverting the lockout means restoring `AuthenticateUserService`'s account
lock and dropping the table and the two `user` columns (the migration's `down()`). Failure counts
are not worth keeping across a revert: they reset on a success anyway. Nothing in the API contract
changes except which 429 a client sees.

## Implemented by

- `backend/src/Account/Domain/SignInSource.php`, `LoginFailure.php`, `LoginFailureRepository.php`,
  `AccountFailures.php`; `backend/src/Account/Infrastructure/Repository/DoctrineLoginFailureRepository.php`;
  `DoctrineUserRepository::recordFailedLogin`
- `backend/src/Account/Application/Service/RecordFailedSignInService.php`,
  `AuthenticateUserService.php`, `SignInService.php`
- `backend/migrations/Version20261210180000.php`
- `backend/config/packages/rate_limiter.yaml`, `backend/config/services.yaml` (the registry),
  `backend/src/Api/Attribute/RateLimit.php`, `backend/src/Api/Listener/RateLimitSubscriber.php`, and the
  `#[RateLimit]` attributes of `LoginController`, `VerifyTwoFactorController`,
  `UseTwoFactorRecoveryController`, `ExportMyDataController`, `EraseMyAccountController`
- `backend/src/Account/Infrastructure/Security/OtpTotp.php`,
  `backend/src/Account/Application/Service/RotateRefreshTokenService.php`,
  `backend/src/Account/Infrastructure/UserAclVersionProvider.php`
- Tests: `tests/Integration/Account/LockoutIsPerSourceTest.php`, `FailedLoginCountIsAtomicTest.php`,
  `RefreshRefusesAnAccountThatCannotSignInBeforeRotatingTest.php`, `AclVersionBumpIsAtomicTest.php`,
  `TotpCodeIsAcceptedOnceTest.php`; `tests/Functional/Account/CredentialGuessingLimitsTest.php`,
  `TokenRevocationTakesEffectImmediatelyTest.php`; `tests/Unit/Account/SignInSourceTest.php`,
  `OtpTotpToleranceTest.php`
