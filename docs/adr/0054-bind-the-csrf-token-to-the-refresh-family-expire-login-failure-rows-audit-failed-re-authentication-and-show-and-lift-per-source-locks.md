# 0054. Bind the CSRF token to the refresh family, expire login failure rows, audit failed re-authentication, and show and lift per-source locks

- **Status:** accepted
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Completes the follow-ups that ADR-0050, ADR-0052 and ADR-0053 left open. Amends ADR-0053 (the CSRF
check is now also bound to the session), ADR-0050 (`login_failure` has a retention; the
administrator sees and lifts per-source locks) and ADR-0052 (a refused re-authentication is
recorded). Finding IDs refer to the security review this change answers.

## Context

Five things were recorded as "not done" in the previous three records, each small and independent:

1. **The CSRF token was not tied to the session (#55).** ADR-0053 made a missing CSRF cookie a
   refusal whenever a credential cookie is present. A request that carries a cookie *and* a header
   with the same value still passes, whoever chose the value. A party that can set cookies for the
   site (a sibling subdomain, for the refresh cookie, which has no `__Host-` prefix, ADR-0031) can
   choose both. Equality of cookie and header proves the header was written by a page that could
   read the cookie; it says nothing about whether that cookie belongs to the refresh token it
   travels with.
2. **`login_failure` rows were never removed** unless the same source later signed in successfully
   or the account was erased (ADR-0050). Each row is a digest of an address next to an account.
3. **A refused re-authentication left no trace (ADR-0052).** The wrong password or code before
   "turn off my second factor" and "delete my account" is a refusal, a refusal rolls its transaction
   back (ADR-0049), and the audit event was written inside that transaction.
4. **The administrator saw only the account-wide lock (ADR-0050).** Since the lock is per account
   and source, the person asked to help an owner who is refused from their own address saw
   "not locked". There was also no way to lift a lock: "Entsperren" on the screens reactivates a
   suspended account (a status change) and clears nothing.
5. **The list screens only toasted a refusal (ADR-0053).** Users, groups and roles kept a row, a
   checked box or an open dialog from before the server said no.

## Decision

**1. A refresh token's family remembers a hash of its CSRF token.** `refresh_token.csrf_hash` holds
the SHA-256 of the CSRF value issued with the token. `CompleteSessionService` generates the value
and `StartSessionService` stores its hash when a session starts (sign-in, both second-factor
completions, the session re-issued by a password change). `POST /auth/refresh` passes the CSRF
cookie to the rotation, which refuses with the same `401` as any invalid token when the hash of
what was presented is not the stored one, *before* anything is consumed. The successor gets a new
CSRF token and its hash, so the pair changes with every rotation and one seen once is of no use
after the next. The check runs after the reuse check and the usability check, so a stolen
already-rotated token is still reuse and revokes the family; a mismatch on a live token is not
reuse (the holder of the real pair has done nothing wrong) and neither consumes nor revokes.
Families issued before the migration have no hash. They are accepted once and bound from their
first rotation on, so deploying signs nobody out; the window closes by itself within the 30 days a
token lives. `/auth/login` and `/auth/logout` keep ADR-0053's rule unchanged.

**2. The retention job for `login_failure` is part of `app:gdpr:purge`.** That command is the one
the operator already schedules for expired refresh tokens; there is no scheduler, cron or worker in
the stack (the command is run from the host, as `docs/OPERATIONS.md` now says). A row is removed
when its last failure (`updated_at`) is older than 24 hours and it is not locked at that moment.
`PurgeExpiredLoginFailuresService` owns the rule, reached from Audit through `AccountFacade` like the
token purge. The day is not arbitrary: the longest lock is an hour, and the count is the memory the
doubling backoff works from. A retention shorter than the lock would let a source wait its lock out,
start again from a count of one and have five free guesses for every hour; with a day, a source that
keeps failing keeps its count (every failure renews `updated_at`), and one that stops for a day gets
a clean slate. `--before` keeps meaning "tokens that expired before" and does not move this.

**3. A refused re-authentication is returned out of its transaction, and recorded.**
`ConfirmIdentityService` returns the refusal instead of throwing it, after writing a
`reauthentication_failed` event whose actor is the account, with the payload
`{purpose: disable_mfa|erase_account, failed: password|code}`. The password and the code are never
stored, nor their length. Both callers (`DisableTwoFactorService`, `EraseOwnAccountService`) return it
out of their own `Atomically::run` and throw it after the commit, the pattern ADR-0049 set for the
refusals that must leave a trace. Nothing but the event has been written when the check refuses
(a spent TOTP step is written only after a successful verification), so committing a refused check
loses nothing. The return value carries `#[\NoDiscard]` (PHP 8.5) so a caller that drops it, and
would carry on as if the check had passed, gets a warning, and every test run fails on one. "Failed
= code" is recorded separately because it means the password was right: that is the case to read
twice.

**4. Per-source locks are listed and can be lifted.**
- *Seeing.* `GET /admin/users/{id}` (permission `user.read`, as before) gains
  `security.sourceLocks`: the sources locked now, up to 20, longest lock first, each as
  `{source, failedCount, lockedUntil}`. `source` is the first six hex characters of the stored
  SHA-256 digest. A digest of an IPv4 address is brute-forceable in full (2^32 candidates), so the
  prefix is cut to 24 bits: about 256 addresses of the IPv4 space share each one, which keeps it
  usable to tell two locks apart or to quote in a ticket and useless for naming an address.
- *Lifting.* `DELETE /admin/users/{id}/sign-in-locks` (permission `user.update`, the one that already
  guards the other writes on an account, so no new permission) clears the account-wide lock, resets
  both account counters, and deletes every `login_failure` row of the account, in one transaction
  under the account's row lock. It goes through `LoadAdministeredUserService`, so the privilege
  ceiling of ADR-0047 applies (the target must be visible, and a delegate cannot act on an account
  that holds more than they do), and records `sign_in_locks_cleared` with the administrator as actor.
  It is not refused on the administrator's own account: lifting a lock grants nothing a correct
  password does not.
- *The existing "unlock" does not lift locks.* "Entsperren" is `PATCH /status` back to `active` and
  never touched `locked_until` or `login_failure`. It still does not: reactivation is a statement
  about an administrator's decision to suspend, a lock is the sign-in defence working, and tying them
  together would let reactivating an account silently discard a defence an administrator did not
  look at. The detail screen has its own action for it.

**5. A refused list action reloads the list quietly and puts the screen back.** `usePaginatedResource`
gains `reload()`: no skeleton, and a failed reload keeps the rows instead of replacing them with an
error. `useListAction(reload)` is `useAsyncAction` that calls it after any failed write. A dialog is
closed when the server decided against the change and the refusal says the thing is no longer as it
was: 403, 404, 409 for a confirmation or a set (delete, a role's permissions, a group's roles or
members); 403, 404 only for a form (a taken name is a 409 or 422 and stays open to be corrected).
The server's English `detail` is shown as it is, as in ADR-0053. The lists have no control that
writes on change; their checkboxes edit a draft held by the dialog, so there is no box whose bound
value fails to move, and the draft of a refused save is discarded with its dialog. The detail screen
(ADR-0053) shows the new rows in German, with the explanation behind the info icon (ADR-0046).

## Consequences

### Positive

- A refresh needs the CSRF token issued with the session, not any matching pair: a refresh cookie
  planted in a browser that holds someone else's CSRF cookie, or the reverse, is refused, and so is
  a pair the attacker made up.
- `login_failure` stops growing without bound, and what it keeps is bounded to what the backoff needs.
- "Someone tried to delete or unlock this account with the wrong password" is in `security_event`,
  with the right actor and without any secret.
- An owner who is refused from their own address is visible to the administrator, and can be
  helped without suspending and reactivating the account.
- The list screens show the truth after a refusal.

### Negative

- **A refresh token is only as good as its CSRF cookie now.** A client that loses its CSRF cookie
  while keeping the refresh cookie cannot refresh (the subscriber already refused that); it signs in
  again. A browser extension or a second tab that overwrites the CSRF cookie with a value of its own
  breaks the refresh the same way. The cookie is issued with the refresh cookie and lives as long, so
  neither happens in normal use.
- **An attacker who can plant both cookies still can.** The binding proves that the CSRF value came
  with this refresh token; it does not prove that the browser is the one that got both. A sibling
  subdomain that can set a non-`__Host-` cookie cannot set the `__Host-` CSRF cookie in a
  conforming browser, so it cannot make a pair of its own; a client that ignores the prefix can, and
  for it the attacker's own session is back to the old model. That is login CSRF into the
  attacker's account, which the binding narrows and does not close.
- **Unbound families live for up to 30 days after the deploy.** They accept any matching pair once,
  then are bound.
- **A mismatch is refused silently.** It is the same `401` as an unknown token and writes no event;
  a burst of them is visible in the access log and the rate limit, not the audit trail. An event for
  it would be cheap to add and is left for when someone reads it.
- **Retention forgets a count after a day.** A source that guesses four times a day for ever is never
  locked (its row is removed on the day it would have been the fifth). That is four guesses a day per
  source, below what the per-account ceiling and the `login` limiter already allow.
- **The purge needs to be scheduled by the operator,** as it already did for tokens. If it is not,
  nothing is lost beyond today's behaviour.
- **`confirmIdentity` returning instead of throwing is an easy API to misuse.** `#[\NoDiscard]` and
  the two functional tests of the callers are what stand behind it.
- **A lock lifted by an administrator resets the counts** as well. An attacker who has the
  password does not benefit; one who only guesses starts again at zero, which is the same as the
  owner succeeding once.
- The list of source locks is capped at 20, and a source whose lock has run out is not shown even
  though its count is still kept.

## Alternatives rejected and why

- **A CSRF token derived from the refresh token (HMAC under a server key), so nothing is stored.**
  It would bind without a column, but the refresh token is rotated on every use and the CSRF cookie
  would have to be re-issued in lock step by the same request, and the token is in the cookie the
  moment it is derived: an attacker holding a refresh token (which is the case being defended, a
  planted or stolen one) can compute the matching CSRF value as well as the server. Storing a hash of
  an independent random value is what makes the value unforgeable by someone who has the refresh
  token.
- **Refusing an unbound family at deploy.** It signs every user out on the deploy for a protection
  that matters when someone plants a cookie, not for sessions that exist already.
- **Revoking the family on a mismatch.** An attacker who has captured only a refresh cookie could then
  end the victim's sessions at will by presenting it with the wrong CSRF token. Revocation is for
  reuse, which needs a token that was really consumed.
- **A separate command for `login_failure`.** One more thing for the operator to schedule, in a stack
  that has no scheduler; the data is of the same kind (a digest of an address, kept for no reason once
  it is old) as what `app:gdpr:purge` already purges.
- **Deleting rows after the lock expires (an hour), or after the window of the account ceiling.**
  Resets the backoff each time the lock runs out; see the retention above.
- **A Postgres cron or a Symfony Scheduler worker.** New moving parts, and the Scheduler needs a
  `messenger:consume` process that the stack does not run.
- **Auditing the failure in a separate transaction or connection.** A second connection to write one
  row, with its own failure modes, where returning the refusal out of the transaction uses what is
  there and what ADR-0049 already prescribes.
- **Recording the failure in the controllers.** It would put a decision about auditing in the Api
  layer and miss the next caller of the check.
- **Throwing from `ConfirmIdentityService` and catching at the two callers.** Each caller would have
  to tell this refusal from the others it can raise (no enrolled factor, an unknown account) by
  something other than its type, and the next caller would have to copy the pattern.
- **Showing the whole digest, or the address.** Either one is a list of the addresses people sign in
  from, which the digest was introduced to avoid (ADR-0050).
- **A new permission for lifting locks** (`user.unlock`). It would split `user.update`, which already
  covers resetting a password and ending sessions, and both of those are far more powerful than
  lifting a lock.
- **Clearing locks when an account is reactivated.** See the decision.
- **Reloading with the existing `load()`.** It blanks the list with a skeleton, and with an error
  state when the reload fails, which turns a network blip after a refusal into an empty screen.
- **Closing every dialog on every failure.** A taken name or a validation error is a reason to
  correct the form, not to throw the draft away.

## Reversal cost

- **CSRF binding: cheap.** Drop `acceptsCsrfHash` from `RotateRefreshTokenService`; the column can
  stay (the migration's `down()` drops it). Tokens issued meanwhile simply stop being checked.
- **Retention: cheap.** Remove the call in `PurgeExpiredDataService`; rows then accumulate as before.
- **Failed re-authentication event: cheap.** Events already written stay in the log.
- **Source locks and the lift endpoint: cheap.** Additive in the response, one route.
- **List behaviour: cheap.** View code only.

## Implemented by

- `backend/migrations/Version20261211120000.php`;
  `backend/src/Account/Domain/RefreshToken.php` (`acceptsCsrfHash`),
  `backend/src/Account/Application/Service/StartSessionService.php`, `CompleteSessionService.php`,
  `RotateRefreshTokenService.php`, `RefreshSessionService.php`;
  `backend/src/Api/Account/RefreshController.php`
- `backend/src/Account/Application/Service/PurgeExpiredLoginFailuresService.php`,
  `backend/src/Account/Application/AccountFacade.php`,
  `backend/src/Audit/Application/Service/PurgeExpiredDataService.php`,
  `backend/src/Audit/Infrastructure/Console/PurgeExpiredDataCommand.php`,
  `LoginFailureRepository::deleteQuietSince`; `docs/OPERATIONS.md`
- `backend/src/Account/Application/Service/ConfirmIdentityService.php`, `DisableTwoFactorService.php`,
  `backend/src/Audit/Application/Service/EraseOwnAccountService.php`,
  `backend/src/Shared/Domain/ReauthenticationPurpose.php`, `SecurityEventType` (`ReauthenticationFailed`)
- `backend/src/Account/Domain/SourceLock.php`, `LoginFailureRepository::activeLocksOf` and
  `clearAllOf`, `UserRepository::clearLock`,
  `backend/src/Account/Application/Service/ClearSignInLocksService.php`, `DescribeUserService.php`,
  `backend/src/Api/Account/ClearSignInLocksController.php`, `Response/DescribeUserResponse.php`,
  `SecurityEventType` (`SignInLocksCleared`)
- `frontend/src/composables/usePaginatedResource.ts` (`reload`), `useListAction.ts`,
  `frontend/src/views/admin/UsersListView.vue`, `GroupsListView.vue`, `RolesListView.vue`,
  `UserDetailView.vue`, `frontend/src/api/admin/users.ts`, `auditEvents.ts`
- Tests: `RefreshIsBoundToTheSessionsCsrfTokenTest`, `RefreshTokenTest`,
  `PurgeRemovesExpiredLoginFailuresTest`, `PurgeExpiredLoginFailuresServiceTest`,
  `SensitiveChangesNeedReauthenticationTest`, `ConfirmIdentityServiceTest`,
  `AdminSeesAndClearsSignInLocksTest`, `AdminActionsAreBoundedByTheActorTest`;
  `UsersListView.spec.ts`, `GroupsListView.spec.ts`, `RolesListView.spec.ts`,
  `UserDetailView.spec.ts`, `usePaginatedResource.spec.ts`
