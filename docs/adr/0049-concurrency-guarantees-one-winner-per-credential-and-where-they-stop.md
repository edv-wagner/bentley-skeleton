# 0049. Concurrency guarantees: one winner per credential, and where they stop

- **Status:** accepted
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0002 (refresh rotation and reuse detection), ADR-0011 (the failed-login counter and
lockout), ADR-0021 (the ACL cache is invalidated by bumping `acl_version`), ADR-0026 (the second
factor), ADR-0047 (the last super administrator is protected) and ADR-0048 (revocation takes
effect on the next request). Finding IDs below refer to the security review this change answers.

## Context

Every check in the account and ACL services was written as read, decide in PHP, write. That is
correct for one request at a time and wrong for two. Each of the following was reported
separately and has the same shape: two requests both read a state that allows them, and both act.

- **Refresh rotation** read the token, tested `isUsed()` and inserted a successor. Two requests
  presenting one token both passed and both minted a successor, so reuse detection, which exists
  to notice exactly this, never ran (#23, #50). A rotation in flight when "sign out everywhere"
  ran inserted its row after the revocation and kept a thirty-day family alive (#46).
- **Recovery codes** were read, tested and marked used in PHP. Two requests spent one code and
  each opened a session (#24, #49). A code deleted by a factor reset in that gap was "burned" by
  an UPDATE that matched nothing, and the session was opened anyway (#47).
- **The failed-login counter** was incremented on a copy of the row. Concurrent failures each
  wrote the same value, so a burst of guesses counted as one and the lockout threshold moved out
  of reach (#44, #48).
- **ACL deletion** bumped `acl_version` before the delete committed, as ADR-0021 prescribes ("bump
  before the cascade"). A reader between the two cached a decision computed from the data that
  was about to go under the NEW version, which nothing then invalidated (#30, #31, #51, #52).
- **TOTP** accepted a code for as long as its window was open, any number of times: a code seen
  once (over a shoulder, in a proxy log, relayed by a phishing page) completed a login (#26, #28).
- **The ACL cache** lives for five minutes and is keyed by version. Time passing is not a write,
  so a decision made from an entry that expired a minute later was served for the other four
  (F-0ed37ba92d).
- **The last super administrator** (ADR-0047) was a pre-check with no lock: two administrators
  each removing a different one of the last two both read "one will remain".
- **A sign-in** that had verified the old password and finished more than a second after an
  administrator's reset opened a session the reset never reached; ADR-0048's revocation is by
  timestamp and only covers sessions that started before it. The password upgrade on a
  successful login could also write the old password's new hash over the reset's.

## Decision

Concurrency is closed in the database, with the narrowest primitive that does the job, and a
test holds the second request in the gap on purpose. There is no sleep or retry anywhere.

1. **State that is consumed is consumed by a conditional UPDATE.** A refresh token is consumed by
   `UPDATE ... SET used_at ... WHERE id = :id AND used_at IS NULL AND revoked_at IS NULL`, a
   recovery code by `... WHERE user_id AND code_hash AND used_at IS NULL`, a TOTP step by
   `... WHERE last_totp_timestep IS NULL OR last_totp_timestep < :step`. Exactly one request
   gets one affected row; every other request gets zero and is refused. Nothing that depends on
   the outcome (the successor token, the session) is created before the row count is known. A
   zero on a refresh token is reuse (ADR-0002 is unchanged: the family is revoked and the event
   recorded).
2. **A counter is moved by the database.** `failed_login_count = failed_login_count + 1 ...
   RETURNING failed_login_count`; the lock is computed from the returned value, and
   `locked_until` only ever moves later (`GREATEST`). The lockout policy itself is unchanged.
3. **Everything that opens, renews or ends a session takes the account row first.** Rotation,
   sign-in, both second-factor completions, recovery codes, revoke-all, password change and
   reset, factor enrolment, disable and reset run in one transaction that starts with
   `SELECT ... FOR UPDATE` on the user (`UserRepository::lockById`). Of any two of them, one is
   entirely before the other, and the later one reads what the earlier one committed. This is
   what closes the gap between revoking and inserting (#46), between a factor reset and a code
   in flight (#47), and between a password reset and a sign-in that verified the old password:
   sign-in compares the credential it verified with the one stored, under the lock, and fails
   like a wrong password if they differ.
4. **A TOTP code is accepted once.** `user.last_totp_timestep` records the step of the last
   accepted code; a code for a step at or before it is refused, as a wrong code, with the same
   message and the same audit event (RFC 6238 section 5.2). `Totp::verify` returns the matched
   step; the recorded step moves only through the conditional UPDATE above, so two requests
   presenting one code cannot both advance it. Confirming enrolment spends its code too.
   Removing or resetting the factor clears the step: it belonged to the secret that went.
5. **ACL deletes bump after the delete.** The affected users are collected before the delete
   (afterwards the memberships are gone), the delete is flushed, and only then are their versions
   bumped. This reverses ADR-0021's "bump before the cascade": the bump is a statement about
   data that has already changed, so a reader can no longer cache pre-delete data under the
   post-bump version. Where the delete runs in a transaction (groups, because the guard needs
   one), the bump commits with it, and a reader sees either both or neither.
6. **A cached decision never outlives the entry that made it.** `PermissionDecision` carries
   `validUntil`, the earliest `expiresAt` among the live entries it was computed from, and
   `AclCache` stores it for the shorter of that and the TTL. Caching is shortened, not switched
   off; a decision that rests on no time-boxed entry keeps the full five minutes.
7. **The last-super-administrator check is serialised by an advisory lock.** Every method of the
   guard calls `pg_advisory_xact_lock` before it reads, and the lock lasts until the CALLER's
   transaction ends, so each service that calls the guard (revoke role, group delete, member and
   role changes, status change, erasure) runs guard and change in one transaction. The guard
   throws if it is called outside one: a lock released before the change would be worse than none,
   because it would look like protection.
8. **`Atomically::run` instead of Doctrine's `wrapInTransaction`.** Doctrine closes the entity
   manager on any exception. A domain refusal is an answer, not a fault, and the request goes on
   to render it and to write what follows it; so a refusal rolls the transaction back and leaves
   the manager open, and any other exception closes it as Doctrine would. Work whose side
   effects must survive a refusal (the revocation of a token family and the reuse event) returns
   the refusal out of the transaction and throws it after the commit.

## Consequences

### Positive

- Each defect above is closed by a property the database enforces, not by an assumption about
  timing, and each has a test that reproduces the interleaving deterministically and was run
  failing before the change.
- Revocation, a reset and a sign-in no longer race: whichever is second sees the other's effect.
- A TOTP code that was observed is worthless afterwards.

### Negative

- **The user row is a lock.** Requests that change one account's sessions queue behind each
  other. They are short, there is no lock timeout configured and none is needed at this scale;
  an operator who sees stalls looks in `pg_locks` for a transaction that was left open.
- **The advisory lock is global.** Every change that could remove a super administrator
  serialises, for the length of its transaction. Those are rare administrative actions.
- **Row locks are only observable with committed data.** The suite runs each test in a rollback
  transaction on one connection, where a lock cannot be seen from a second connection. The lock
  tests opt out of that (`#[SkipDatabaseRollback]`), clean up after themselves, and assert at the
  moment of the write that a separate connection cannot take the row; the interleaving tests use
  `RaceWindow`, which changes the database at a chosen statement. That a lock is released after
  the commit is a property of Postgres, not something the suite proves.
- **Under `RaceWindow` the rival shares the loser's transaction**, so when the loser's transaction
  rolls back the rival's rows go with it. Some assertions therefore read "at most one", not "one".
- `SignInService` and `AuthenticateUserService` now write in a transaction on the login path.

### Not covered, on purpose

- **`acl_version` is a read-modify-write.** Two concurrent bumps of one user can write the same
  value. Its effect is a cache that is not invalidated twice, not one that is not invalidated; but
  it is the same class of defect and should be a single `UPDATE ... SET acl_version = acl_version
  + 1` when the cache is next touched.
- **An MFA challenge issued before a password reset can still be exchanged** for a session
  within the challenge's own lifetime. The family check and the user lock narrow it; closing it
  needs the challenge to carry the credential version.
- **`RefreshSessionService` rotates before it checks that the account may still sign in.** The
  rotation is consumed and the next step refuses; harmless, but not minimal.
- **TOTP tolerance is one second, not one step.** The library's `leeway` is in seconds. The
  comment in `OtpTotp` claimed a window of one 30-second step either side; the code never gave
  that. Acceptance is unchanged by this ADR, and widening it to the step before and after (so
  that a phone whose clock is 20 seconds out works) is a product decision, to be made together
  with the replay rule, which already makes a wider window safe.
- **The lockout is per account** (ADR-0011). Changing it to per account and address is a
  separate decision; this one only makes the count it is based on true.
- The Redis cache adapter is not exercised by the suite, which uses array adapters.

## Alternatives rejected and why

- **Optimistic versioning (`#[ORM\Version]`) on the user.** Detects a lost update after the fact
  and needs a retry loop around each service; a retry loop is how a deterministic test becomes a
  flaky one. A lock makes the second request wait and read the truth instead.
- **Serializable isolation.** Correct, and a global setting with its own failure mode
  (serialization failures anywhere) for a problem that is confined to a handful of rows.
- **A Redis lock.** A second system to be correct about, with no transaction to commit with: the
  lock could be released while the change it protected was still uncommitted.
- **Uniqueness constraints only.** They stop a duplicate successor but not a successor created
  after a revocation, a session after a reset, or a code spent after its factor was removed.
- **A new port for "lock this account".** One implementation, one database. `UserRepository` is
  the port, and `lockById` is its method.
- **Switching the ACL cache off for time-boxed grants.** Loses the cache for the very entries that
  are consulted most while they are live; capping the lifetime costs nothing.

## Reversal cost

Moderate. The lock and the conditional UPDATEs are local to the services listed below and each
has a test that fails when it is removed. The migration adds one nullable column
(`user.last_totp_timestep`); dropping it is its `down()`. Reverting item 5 reintroduces the stale
cache after a delete.

## Implemented by

- `backend/src/Shared/Application/Atomically.php`
- `backend/src/Account/Domain/UserRepository.php` (`lockById`, `recordFailedLogin`, `lockUntil`,
  `advanceTotpTimestep`), `RefreshTokenRepository::consume`, `MfaRecoveryCodeRepository::spend`
  and their Doctrine implementations
- `backend/src/Account/Application/Service/`: `RotateRefreshTokenService`,
  `UseTwoFactorRecoveryService`, `AuthenticateUserService`, `SignInService`,
  `VerifyTwoFactorService`, `ConfirmTwoFactorService`, `RevokeAllSessionsService`,
  `ChangePasswordService`, `ResetUserPasswordService`, `AdminResetTwoFactorService`,
  `DisableTwoFactorService`, `ChangeUserStatusService`
- `backend/src/Acl/Application/`: `AclCache`, `PermissionResolver`, `Service/DeleteGroupService`,
  `Service/DeleteRoleService`, `Service/LastSuperAdminGuardService` and its callers
- `backend/migrations/Version20261210170000.php`
- Tests: `tests/Integration/Account/` (`RefreshRotationIsAtomicTest`, `RecoveryCodeIsSpentOnceTest`,
  `FailedLoginCountIsAtomicTest`, `TotpCodeIsAcceptedOnceTest`,
  `SignInDoesNotOutliveAPasswordResetTest`, `SessionChangesHoldTheAccountLockTest`),
  `tests/Integration/Acl/` (`DeletionInvalidatesCachesAfterTheDeleteTest`,
  `LastSuperAdminChecksAreSerialisedTest`), `tests/Unit/Acl/AclCacheLifetimeTest.php`,
  `tests/Support/RaceWindow.php`
