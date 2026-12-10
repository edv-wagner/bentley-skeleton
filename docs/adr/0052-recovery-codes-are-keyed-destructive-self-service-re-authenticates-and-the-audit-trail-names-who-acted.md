# 0052. Recovery codes are keyed, destructive self-service re-authenticates, and the audit trail names who acted

- **Status:** accepted (the unrecorded failed re-authentication is done in ADR-0054)
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0026 (how recovery codes are stored, and what turning the second factor off needs),
ADR-0012 and ADR-0017 (what the audit trail records and what the entity history may copy) and
ADR-0038 (the backup the production stack writes). Finding IDs below refer to the security review
this change answers.

## Context

Five things in the account and audit code each let the secrets, or the record of who did what,
leak or lie:

1. **Recovery codes were hashed with plain SHA-256 (#15, F-9695b7e511).** A code is ten random
   digits, 10^10 values, which one GPU hashes through in minutes. Anyone who could read a copy of
   the `mfa_recovery_code` table could recover every unused code and the account it belongs to, and
   spend it. ADR-0026 chose the hash for refresh tokens' reason (256 bits of CSPRNG output cannot be
   searched), which does not carry over to a ten-digit number.
2. **The backup was readable by every local user (#17).** `pg-backup` ran as root with Docker's
   default umask, so the dump (every password hash, the encrypted TOTP secrets, the recovery-code
   hashes) was `0644` in a directory Docker had created `0755`. That is what made 1 reachable.
3. **A session was enough to remove the second factor or the account (#20, #39).**
   `DELETE /api/v1/account/mfa` and `DELETE /api/v1/me` asked for nothing beyond the cookies. A
   cookie lifted from an unlocked browser could strip the factor that protected the account, or
   destroy it.
4. **The audit trail was missing or misattributed (#33, #37, #42).** Creating and editing groups
   and editing roles recorded nothing, and the actor was received by the controller and dropped. An
   administrator's erasure of another account was recorded with the erased account as the actor and
   the administrator's address and user agent filed under it.
5. **Two smaller leaks.** The erasure placeholder `erased-<id>` was an ordinary username, so anyone
   who could create an account and knew a victim's id could register it first and make the victim's
   erasure fail on the unique constraint (#56). And the entity-history ignore list named database
   columns (`password_hash`) where the auditor compares Doctrine field names (`passwordHash`), so it
   matched nothing, and it left out the TOTP secret fields altogether (F-de32b63854).

## Decision

**Recovery codes are stored as HMAC-SHA-256 under a key derived from `TOTP_SECRET_KEY`.** The key is
`HKDF-SHA-256(TOTP_SECRET_KEY, info = "bentley/mfa-recovery-code/v1")`, so there is no new secret to
provision, and the TOTP encryption key itself is never used as an HMAC key. A `hash_scheme` column
(`sha256` or `hmac-sha256`) says how a row was hashed. Codes minted before this change cannot be
rewritten, their plaintext being gone, so they stay valid until they are used or their owner
generates a new set, and every code minted from now on is keyed. `MfaRecoveryCodeRepository::spend`
is still the one place a presented code is matched, still one conditional `UPDATE`; it hashes the
presented code both ways and each hash only matches a row of its own scheme, so a stored legacy hash
(which a reader of the table has) cannot open a row that is supposed to need the key.

**`pg-backup` runs `umask 077`**, so a dump is `0600`. The directory is the operator's to protect:
`docs/OPERATIONS.md` now says to create `BACKUP_DIR` `0700` before the first run.

**Removing the second factor and erasing one's own account re-authenticate.** Both take the current
password in the request body and, when a factor is enrolled, a fresh TOTP code. `ConfirmIdentityService`
does the check under the account's row lock and spends the code's time step like any other TOTP
check, so a code that signed the owner in a moment ago, or that was seen over a shoulder, works once.
Every failure is one refusal, `403` ("The password or the authentication code is incorrect."), not
`401`: the session is fine, and the SPA answers a `401` by refreshing the session and replaying the
request, which would double every guess. The two endpoints keep their `#[RateLimit]` (`mfa_disable`
10 per hour, `account_erase` 5 per hour, both per user). They charge every request, a refused one
included, and that is what bounds guessing the password and the code through them; a test pins it.
The SPA asks in a dialog (password, plus the code when a factor is enrolled).

**The audit trail names who acted.** `CreateGroupService`, `UpdateGroupService` and
`UpdateRoleService` record the actor, and an edit records what the group or role looked like before
and after. The erasure event names whoever pressed the button as the actor and the erased account as
`subjectId`, as the other administrator events do, and the sessions the erasure ends are attributed
the same way.

**The erasure placeholder is `erased:<id>`.** A colon is outside the characters a username may
contain, so it cannot be registered in advance. The create and update requests also refuse any
username that starts with `erased`, which keeps the old `erased-<id>` placeholders of accounts erased
before this change from being taken over.

**The entity-history ignore list names Doctrine fields** (`passwordHash`, `tokenHash`, `codeHash`,
`totpSecretEncrypted`, `totpSecretEncryptedProvisional`), and a test asks the configured auditor, for
every audited entity and every mapped field whose name contains `hash` or `secret`, whether it would
record it.

## Consequences

### Positive

- A dump no longer hands over usable recovery codes: guessing them offline now needs
  `TOTP_SECRET_KEY`, which a database backup does not contain.
- The two actions that would let a thief keep the account, or destroy it, need the secrets the thief
  does not have.
- "Who changed this group, and who erased that account?" has an answer in `security_event`.

### Negative

- **Keyed codes are only as safe as `TOTP_SECRET_KEY`.** Someone who reads the database and the secret
  can still search the 10^10 codes. That is the same bar as reading the TOTP secrets, which this key
  already protects, so it adds no new way in, but it is not a password hash.
- **Rotating `TOTP_SECRET_KEY` now also invalidates keyed recovery codes**, not only the encrypted TOTP
  secrets (ADR-0029): owners have to re-enrol, which mints new codes. A stored hash is not
  recomputable, so there is no "rotate with both keys" path for them.
- **Legacy codes stay weak until used or replaced.** There is no way to upgrade a row whose plaintext
  we do not have. An owner who wants to be out of that window generates a new set (disable and
  re-enrol).
- **A TOTP code can be spent only once, so a user who has just signed in with the current code has to
  wait for the next one** before disabling the factor or erasing the account. The dialog says so.
- A failed re-authentication is not written to `security_event`. The failure is raised inside the
  transaction that would hold the event, and a refusal rolls it back (ADR-0049); the rate limit is
  what bounds it for now.
- `DELETE` requests now carry a JSON body. Every client of those two endpoints has to change, and a
  proxy that strips bodies from `DELETE` would break them.
- **Turning on the entity history still breaks every write to a `User`** (open point, not changed
  here). The library names the audit table by appending the suffix to the table name, and the user
  table is `"user"` with its quotes, so the insert it generates is `INSERT INTO "user"_audit`.
  The history is off by default (ADR-0017), which is why nobody noticed, and why the test of the
  ignore list asks the auditor's configuration and not `user_audit`.

## Alternatives rejected and why

- **Recovery codes as argon2id, per row.** The salt would defeat a precomputed table, but the cost
  is paid on every lookup, and with the lookup being the unique hash an unsalted slow hash cannot be
  found by `WHERE code_hash = ?`: the check would have to load every unspent code of the user and
  verify them one by one. A slow hash only multiplies the cost of each guess, and 10^10 guesses
  stay feasible at any cost a server can afford to pay per sign-in; the key takes the offline
  search away altogether.
- **A new `RECOVERY_CODE_KEY` secret.** Cleaner separation, but another secret to provision, mount
  (ADR-0038), back up and rotate in every environment. Deriving it with HKDF under its own context
  string gives key separation without the operations.
- **Invalidating every legacy code in the migration** (a variant of this decision). Safer for the stolen-dump
  case, but it locks out every owner who relies on a code until they re-enrol, on a deploy nobody
  announced. Rejected for now; it is one `DELETE` away if the dumps are believed to have leaked.
- **Longer recovery codes.** Moves the cost of a search rather than removing it, changes what a user
  types over the phone (ADR-0026), and does nothing for the rows that exist.
- **A re-authentication token (a "sudo mode") issued by a separate endpoint.** The right shape once
  more than two actions need it, and it would let the SPA ask once per few minutes. For two actions,
  it adds an endpoint, a stored or signed grant and its expiry for no benefit, and a grant that
  outlives the question is the stolen session again.
- **`401` for a failed re-authentication.** Consistent with a wrong current password on change-password,
  but the SPA client refreshes and replays on `401`, so each wrong guess would be sent twice.
- **A password field only (no code) for accounts with a factor.** Leaves the second factor out of the
  one place a thief with the password would use it to take the factor away.
- **Fixing the quoting of the audit table in this change.** It needs the library to name the table
  from the unquoted name, or the user table to be renamed, and either is a larger change than the
  finding it was found under.

## Reversal cost

- **Keyed codes: moderate.** Dropping `hash_scheme` and the hasher is a small diff, but every keyed
  row would then be unspendable, so it can only be undone by having owners generate new codes.
- **Re-authentication: cheap.** Remove the request body, the service call and the dialog fields. It
  would reopen #20 and #39.
- **Audit attribution: cheap.** It adds payload to events.
- **The placeholder: cheap.** Accounts erased from now on are `erased:<id>`; anything that reads the
  old form has to read both.

## Implemented by

- `backend/src/Account/Application/RecoveryCodeHasher.php`,
  `backend/src/Account/Domain/RecoveryCodeHashScheme.php`, `MfaRecoveryCode`,
  `MfaRecoveryCodeRepository::spend` and `MintRecoveryCodesService`, `UseTwoFactorRecoveryService`;
  `backend/migrations/Version20261211090000.php`
- `backend/src/Account/Application/Service/ConfirmIdentityService.php`, `DisableTwoFactorService`,
  `backend/src/Audit/Application/Service/EraseOwnAccountService.php`,
  `backend/src/Api/Account/Request/ReauthenticationRequest.php`
- `backend/src/Acl/Application/Service/CreateGroupService.php`, `UpdateGroupService.php`,
  `UpdateRoleService.php`; `backend/src/Audit/Application/Service/ErasePersonalDataService.php`
- `backend/src/Audit/Infrastructure/Auditor/AuditorFactory.php`
- `compose.prod.yaml` (`pg-backup`), `docs/OPERATIONS.md`
- `frontend/src/components/ReauthenticationFields.vue`, `frontend/src/views/AccountView.vue`,
  `frontend/src/api/auth.ts`
- Tests: `RecoveryCodesAreStoredKeyedTest`, `RecoveryCodeHasherTest`,
  `SensitiveChangesNeedReauthenticationTest`, `EraseOwnAccountServiceTest`,
  `ErasurePlaceholderCannotBeTakenInAdvanceTest`, `EntityHistoryDoesNotCopySecretsTest`,
  `EraseUserControllerTest`, `GroupWriteControllerTest`, `RoleWriteControllerTest`
