# 0048. Revocation takes effect on the next request through a per-user token marker

- **Status:** accepted
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0002 (the access token is verified without a database read), ADR-0024 (a password
change leaves other sessions alone) and ADR-0026 (the MFA challenge token has no revocation
surface). Finding IDs below refer to the security review this change answers.

## Context

ADR-0002 chose a stateless access token: the signature is the proof, there is no database read
on the authentication path, and the price is a ten-minute window in which a token outlives
whatever should have ended it. The code then grew a second claim on top of that choice. The
docblock of `ChangeUserStatusService` said suspension "revokes every session", and the
revocation helpers all revoke refresh tokens; none of them touched an access token that had
already been issued. Several things followed from the gap, each reported separately:

- A suspended user keeps every permission they had, administrative ones included, for up to
  ten minutes (F-1430eafa5f, F-847b1af6cb). The same holds after "sign out everywhere", an
  administrator's session revocation, an administrator's password reset and an administrator's
  MFA reset. The account's owner pressing "sign out everywhere" because a device was stolen is
  the case where ten minutes matters most.
- The MFA challenge token travels in the same cookie and has no revocation surface at all
  (ADR-0026). One issued before a password reset or revoke-all can still be exchanged, with a
  valid code, for a new thirty-day refresh family opened after the revocation ran
  (X-53ba30f03c).
- Second-factor verification and recovery-code verification mint a session without checking
  that the account may still sign in; only the password path and refresh did (F-20d3cb8c4f).
- Changing your own password ended nothing, so the obvious recovery step after a session theft
  did not remove the thief (F-c9b4cc8ca7).
- Revoking is a bulk UPDATE over the refresh rows that exist when it runs. A rotation or a
  login already in flight inserts its row afterwards, unrevoked, and the family then refreshes
  for thirty days (X-87122fc446, X-9a40eb8af0).
- An administrator's revocation was audited with the account as the actor and the
  administrator's request context, which handed the administrator's address and user agent to
  the account owner through their own data export (X-352a24bc25).

## Decision

**Each account carries a nullable `tokens_valid_after` timestamp. A token issued before it is
refused.** The authenticator, for every request that presents an access token (a pending MFA
challenge included), asks `AccountFacade::acceptsAccessToken(sub, iat)`: no for an account that
cannot sign in, no for an unknown account, no when `iat` is earlier than the marker. The user
row it reads is the one the permission check loads anyway, so on a request that authorizes at
all Doctrine's identity map makes the check free. This is the one database read the
authentication path now has, and it supersedes the "no database read" half of ADR-0002.

The marker is set by:

| Event | Marker |
|---|---|
| suspension, "sign out everywhere", an administrator's session revocation, an administrator's password reset, an administrator's MFA reset, GDPR erasure (all through `RevokeAllSessionsService`) | the start of the **next** full second |
| the owner's own password change | the **current** second |

**Same-second behaviour.** A JWT carries `iat` in whole seconds and so does the column, so a
token minted a few milliseconds before a revocation shares its second with it and the
comparison alone cannot tell them apart. The two cases are decided differently and on purpose:

- A revocation rounds **up**, so every token issued in the second it happens in is refused,
  including one issued after it in the remainder of that second. A person signing in again in
  the same second as an administrator ended their sessions is the cost; they sign in a second
  later. The alternative is a hole exactly where the in-flight requests of F-1430eafa5f and
  X-9a40eb8af0 live.
- A password change rounds **down**, because the session it re-issues for the caller is minted
  in that same second and must be accepted; a future-dated `iat` is not an option, since the
  JWT library checks `iat` against the clock. The cost is that another device's access token minted in the very
  same second as the password change survives until it expires. Its refresh token does not,
  because refresh families are revoked by an exact UPDATE.

Both are tested (`tests/Unit/Account/UserTest.php` for the boundary,
`TokenRevocationTakesEffectImmediatelyTest` for the behaviour).

**Refresh families.** `RotateRefreshTokenService` refuses a presented token whose family began
(the oldest token still stored) before the account's `tokens_valid_after` or before
`password_changed_at`, revokes the family, and records nothing new. A late insert is therefore
dead on its next use, whatever put it there.

**The rest of the review's list.**

- `CompleteSessionService`, the tail every login path ends in, refuses an account that cannot
  sign in (F-20d3cb8c4f). The authenticator now stops the second-factor routes earlier, so this
  is the second line, and it has its own test because nothing reaches it over HTTP.
- `ChangePasswordService` revokes every refresh family, sets the marker and issues the caller a
  new session with the same `amr` they came in with. A caller who proved a second factor to
  sign in is not asked for it again for an act that already required their current password.
  The response is still 204; the new cookies ride on it.
- `RevokeAllSessionsService` takes the actor. An administrator's call records the administrator
  as actor and the account as `subjectId`, so the request context is the administrator's and
  the row is no longer part of the account owner's export. `RevokeUserSessionsService` no
  longer writes a second, duplicate row.
- Confirming and disabling a second factor still end the refresh side only (`endAccessTokens:
  false`). The caller is using the access token that delivers their recovery codes, and the
  flow was designed around it surviving to expiry (ADR-0026).

## Consequences

### Positive

- Suspension, sign-out-everywhere, administrator resets and password changes take effect on the
  next request, not the next expiry. The sentence in `ChangeUserStatusService` becomes true.
- A challenge token issued before a reset cannot be turned into a session.
- A stolen refresh token no longer survives the owner changing their password.
- No new infrastructure: one column, no Redis denylist, no per-request write.

### Negative

- Every authenticated request reads the user row. ADR-0002 called a database read per request
  something the design avoids. In practice the row is loaded for `perm_v` by the first
  permission check anyway (`UserAclVersionProvider` reads it through the same identity map), so
  an authorizing request adds no query.
- Requests that present an access token and never authorize (the public refresh endpoint,
  logout) now pay that one read. The refresh endpoint also answers 401 when the access cookie
  it was sent is revoked, before it looks at the refresh cookie: a client that holds a revoked
  access token and a refresh token must drop the access cookie to refresh. The SPA's refresh
  goes through the same path and simply ends the session, which is right, since refresh families
  are revoked together with the access tokens.
- One-second resolution, with the two rounding choices above. Anything finer would need a
  sub-second claim and a wider column for a window that matters only in the same second.
- Families that already exist for an account whose password changed after the family began are
  refused on their next refresh: ADR-0024 left such sessions alone, and this closes that
  retroactively, at the price of one forced sign-in for those users.
- A login that verified the old password and completes more than a second after the reset
  still opens a valid session; the marker cannot see it because it is issued after the marker.
  Closing that needs the login and the reset to exclude each other (a row lock), which belongs
  with the atomicity work on refresh rotation and failed-login counting, not here.

## Alternatives rejected and why

- **Accept the ten-minute window and document it (the review's option B).** It would leave the
  headline case, suspending an account because it is compromised, ineffective for ten minutes,
  and it leaves the challenge-token exchange open for thirty days. Documenting a window the code
  comments already claimed was closed would be the cheaper fix to a false statement; making it
  true costs one column.
- **A denylist of `jti`s in Redis.** Precise, and no schema change, but it adds a write on
  every revocation and a read on every request that depends on a second store being up and
  consistent, and it can only name tokens it has seen: "everything this account was issued
  before now" is a timestamp, not a set.
- **Reuse the ACL version (`perm_v`).** The version is already in the token. But it changes on
  every role, group and ACE edit by design (ADR-0011: grants take effect without re-login), so
  using it to refuse tokens would sign people out whenever their permissions changed.
- **Shorter access-token lifetime.** Narrows the window, never closes it, and multiplies
  refresh writes, which are already the expensive part of the scheme.
- **Server-side sessions.** Rejected in ADR-0002 and for the same reasons.
- **A future-dated `iat` for the re-issued session at password change.** Would let both cases
  round up, but Lexik validates `iat` against the clock (`LooseValidAt`), so a token stamped a second ahead is
  refused until that second arrives.
- **Clamping every newly issued token to the marker.** Would make a sign-in in the same second
  as a revocation work, and would also make a login that raced a reset look legitimate, which
  is the case the round-up exists to refuse.

## Reversal cost

**Cheap.** Remove the call in `CookieTokenAuthenticator` and the revocation reverts to ADR-0002
behaviour; the column and the family check can stay or go (a migration drops the column,
`tokens_valid_after` has no other reader). The behaviour change visible to clients is that
revoked access tokens stop working; nothing in the API contract moves except that
`POST /api/v1/auth/change-password` now sets cookies on its 204.

## Implemented by

- `backend/src/Account/Domain/User.php` (`tokensValidAfter`, `refuseTokensIssuedBefore`,
  `acceptsTokenIssuedAt`, `acceptsSessionStartedAt`) and
  `backend/migrations/Version20261210150000.php`
- `backend/src/Api/Security/CookieTokenAuthenticator.php`,
  `backend/src/Account/Application/AccountFacade.php` (`acceptsAccessToken`),
  `backend/src/Account/Infrastructure/Security/JwtAccessTokenIssuer.php` (`iat` kept)
- `backend/src/Account/Application/Service/RevokeAllSessionsService.php`,
  `ChangePasswordService.php`, `CompleteSessionService.php`, `RotateRefreshTokenService.php`,
  `RevokeUserSessionsService.php`
- tests: `TokenRevocationTakesEffectImmediatelyTest`, `RefreshRefusesSessionsThatPredateARevocationTest`,
  `AdminSessionRevocationIsAttributedToTheAdministratorTest`,
  `CompleteSessionRefusesAccountsThatCannotSignInTest`, `UserTest`
