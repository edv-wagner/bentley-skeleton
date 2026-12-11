# 0053. Close the web and CI gaps: encoded admin paths, CSRF with credentials, ancestor ACL entries, pinned egress, entity history

- **Status:** accepted (the CSRF binding to the refresh family and the list views' reload are done in ADR-0054)
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0002 and ADR-0031 (when the double-submit check may be skipped), ADR-0026 (what the
half-authenticated login sets), ADR-0017 and ADR-0052 (the entity history), and the resolver's
reading of an inherited entry (ADR-0003). Finding IDs refer to the security review this change
answers.

## Context

Seven separate gaps, each small, none sharing code with the others:

1. **Admin API paths were not encoded (#18).** The SPA read the user id from the address bar and
   built `/users/${id}/roles/${role}` from it. An id such as `<uuid>%3F` is decoded by the router to
   `<uuid>?`, so a click on "revoke role" became `DELETE /users/<uuid>?/...`: the `?` ended the path
   and the request reached the erasure endpoint.
2. **The CSRF check passed whenever the CSRF cookie was absent (#54, #55).** The reasoning was that
   no CSRF cookie means no session. It does not: the half-authenticated MFA login sets an access
   cookie and no CSRF cookie, so a forged verify request was accepted by the check and burned the
   victim's attempt budget; and a sibling subdomain can plant a refresh cookie (it has no `__Host-`
   prefix, ADR-0031) and then post a body-less `/auth/refresh`, which signs the victim into the
   attacker's account.
3. **An ancestor's ACL entry was never found (#53).** `findCandidates` required every row to carry
   the *checked* object's class. An entry on a folder is stored as `(Folder, folderId)`, so for a note
   it was never returned: a deny on the folder was ignored, and an allow on it was not inherited.
4. **The scope check read only the new path of a rename (#43).** A pull request that renamed
   application code into `docs/` or to a `*.md` name classified as documentation only, so the required
   test jobs were skipped and reported as passed.
5. **The SSRF guard resolved the name twice (F-cbb79c29c5).** It checked one DNS answer and then let
   the transport look the name up again to connect, so a name that answers differently the second time
   (rebinding, a one-second TTL) reached an address that was never checked.
6. **The address filter was PHP's own (F-9368b9d1ad).** `FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE`
   misses shared address space (100.64.0.0/10), the documentation ranges, 192.0.0.0/24, benchmarking,
   multicast and every IPv6 transition prefix (NAT64, 6to4, Teredo). Its public IPv6 literals were
   refused only by accident, because `parse_url` keeps the brackets and the "address" was then looked
   up as a hostname.
7. **The entity history could not be switched on.** ADR-0052 recorded that with
   `AUDIT_ENTITY_HISTORY=1` every write to a `User` failed. The library names the history table by
   appending the suffix to the table name as Doctrine reports it; the user table is `"user"`, quoted
   because it is a reserved word, so the insert was `INSERT INTO "user"_audit`, a syntax error. Its
   own schema code builds `"user_audit"` correctly, which is the table the migration created.

Item E (the admin screens and the single-account refusals added with the privilege ceiling): the
screens already showed the server's `detail` in a toast, but did nothing else. A refused role toggle
left the box ticked or unticked against reality (the bound value never changed, so Vue had nothing to
patch), a reset dialog stayed open over the toast that explained the refusal, and an account that
was gone, or not visible to the caller, showed a generic error with a retry button that could only
ask again.

## Decision

**Admin paths.** Every id and name that reaches a URL in `api/admin/*.ts` and in the admin calls of
`api/auth.ts` goes through `encodeURIComponent`. `admin/users/:id` matches a UUID only
(`:id(<uuid pattern>)`), so any other address falls through to the existing not-found screen without
reaching a view. The view code is unchanged for this; the two layers are independent on purpose.

**CSRF.** A missing CSRF cookie excuses an unsafe request under `/api/v1/` only when the request
carries neither the access nor the refresh cookie. A present-but-wrong token is refused as before.
`/auth/login` and `/auth/logout` keep the old rule: a person whose CSRF cookie is gone while a stale
credential cookie is not (the credential cookies are `HttpOnly`, so the page cannot clear them) must
still be able to sign in again, which replaces every cookie, or sign out. Neither endpoint acts on an
existing session. To make the rule satisfiable in the MFA window, the pending login now sets a CSRF
cookie next to its access cookie, with the challenge's lifetime; it is not a credential, so ADR-0026's
"nothing that outlives the challenge" still holds. The SPA already echoes the cookie when it exists.

**ACL inheritance.** The resolver passes the chain to `findCandidates` as `ResourceRef` pairs
(class, id), the checked object first. The query matches class-level entries on the checked object's
own class and each object-level entry on the pair of the chain element it names, so
`(Folder, folderId)` is found for a note. An entry is keyed by the class of the object it sits on; the
folder's id under the note's class names nothing that exists and grants nothing. `AclCriteriaBuilder`
needs no change: it refuses `AclParentAware` entities outright, because a collection filter cannot
express a per-row ancestor chain, so no list can disagree with the item check on inheritance.
`AclConsistencyTest` is therefore unchanged, and `InheritedEntriesTest` runs the real query against
the database for the inherited cases.

**CI scope.** `scope.yml` classifies both `filename` and `previous_filename` of every compared file.
A rename of code into `docs/` is code.

**Egress.** `SsrfGuardedHttpClient` resolves once and passes the checked address to the transport
through the `resolve` option (`host => ip`), replacing any entry a caller supplied for that host. The
URL, and with it the `Host` header and the TLS server name, stays the original, so certificates still
verify against the name. A name is refused when *any* answer is non-public. IPv4 answers are preferred
for the pin. The address filter is a new `PublicAddressFilter` that follows the IANA special-purpose
registries (IPv4 and IPv6) and judges an IPv4-mapped IPv6 address by the IPv4 address inside it;
bracketed IPv6 literals are now parsed as addresses. The resolver is an optional constructor closure
so a test can make a name answer differently on the second lookup.

**Entity history.** A listener on the library's `LifecycleEvent`, ahead of the library's own, moves the
suffix inside the quotes (`"user"_audit` becomes `"user_audit"`, `public."user"_audit` becomes
`public."user_audit"`). A name without quotes is untouched, so the other audited entities are
unaffected. `AUDIT_ENTITY_HISTORY` stays `0` by default: this ADR does not decide to turn it on, only
that turning it on works. The history was verified with a test that enables it, changes a user's
password and reads `user_audit` back: the row is written and holds neither hash.

**Admin screens.** The server's `detail` stays English and is shown as it is, in a toast with the
request id; a German UI showing English server text is a separate topic. `useAsyncAction` now returns
the error with a failed result, so a screen can react to what the server decided. The user detail
page reloads after any failed write, puts a role box back as it was, closes a dialog that was
refused (403, 404, 409) so it does not cover the toast, shows "Diesen Benutzer gibt es nicht mehr."
with a way back instead of a retry button on a 404, and goes to the existing no-access page on a 403
for the whole account. The text of those states is written by the views, in German, with the
explanation behind an info icon (ADR-0046).

## Consequences

### Positive

- A crafted address can no longer change which endpoint a button calls, and cannot reach a view at all.
- A forged request carrying only ambient cookies is refused whether it targets the MFA window or the
  refresh endpoint; the planted-refresh-cookie login CSRF no longer starts a session.
- A deny on a parent object applies to its children, as the cookbook says it does.
- A rename can no longer smuggle code past the required checks.
- An address that passed the check is the address that is connected to.
- The entity history can be enabled without breaking writes to `User`.

### Negative

- **Entries stored under the child's class for an ancestor stop applying.** Anyone who wrote
  `(Note, folderId)` to get inheritance has entries that now match nothing. There is no grant endpoint
  in the skeleton and the cookbook never prescribed that form, but an application built on it must
  re-key such rows to the ancestor's own class.
- **A client without its CSRF cookie but with a credential cookie is refused** on every unsafe request
  other than sign-in and sign-out, until it signs in again. The two cookies are issued together with
  the same lifetime, so this is a client that deleted one of them, or an attacker.
- **The pending login sets one more cookie**, and the verify requests of the MFA screen now need the
  header. The SPA's client already adds it whenever the cookie exists; a non-SPA client of those two
  endpoints has to as well.
- **The refresh cookie is still not bound to the browser that got it.** The planted-cookie attack is
  closed by the missing-token refusal, not by proof of origin. An attacker who can also *read* the
  victim's CSRF cookie (script on the same origin) is out of this model anyway.
- **The pin is the first answer, preferring IPv4.** A host with an unreachable first address does not
  fall back to the next one. `resolve` takes a single address per host.
- **The filter is conservative on purpose.** It refuses whole blocks that contain a few reachable
  addresses (192.0.0.9, 2001:1::1), and refuses NAT64 and 6to4 outright. A deployment that legitimately
  reaches a service through NAT64 has to allow-list the host instead.
- **The audit table name is repaired in a listener,** not in the library. An upgrade of the library
  that fixes the same bug makes the listener a no-op (a name without a stray suffix does not match);
  one that changes the payload shape would need a look.
- **The history is still off by default and ADR-0017's "no rows are written" note is out of date:**
  with the history on, rows are written for inserts and updates (tested). ADR-0017 is left as it is,
  as the record of the time.
- The list views (users, groups, roles) still only toast a refused row action; the reload-and-react
  behaviour is on the user detail page, where a stale screen does the most harm.

## Alternatives rejected and why

- **Encoding in the API client (`api.get` and friends) instead of per call.** The client receives a
  finished path string, and cannot tell a separator from a character of an id. Encoding has to happen
  where the segment is known to be one.
- **Binding a hash of the CSRF token to the refresh family** (the second half of #55's fix). It would
  prove that the browser presenting a refresh token is the one that got it, which the missing-token
  refusal does not. It needs a column on the refresh token, a migration, a change to `StartSession`,
  `RefreshSession` and the rotation, and a decision about families issued before the change. That is
  not small, and the attack it addresses (a sibling that can both plant a cookie and read the
  victim's CSRF cookie) is a stronger attacker than the finding assumed. **Recorded as a follow-up.**
- **Requiring the header on sign-in and sign-out too, with no recovery exception.** A stale
  credential cookie with a missing CSRF cookie would then lock the person out of signing in, because
  the cookies that cause it are `HttpOnly`.
- **Keeping the MFA window without a CSRF cookie and exempting the two verify endpoints.** It would
  leave exactly the forged-attempt gap the finding describes, as a list of exceptions that someone
  has to remember to extend.
- **Matching ancestor entries on `resource_id` alone,** or under both the child's and the ancestor's
  class. Ids are unique, so it would work, but it keeps accepting the ambiguous form forever and makes
  the entry's class mean nothing. One rule (the class of the object it sits on) is easier to state,
  test and grant by.
- **Renaming the `user` table** to avoid the quoting. It touches every query, foreign key and
  migration for a defect in a vendored library, and the table name is part of the schema others read.
- **Patching the library in `vendor/`,** or decorating its transaction processor. Neither survives a
  `composer install`, or both copy more of the library than the bug needs. The listener touches one
  string at the one place the library already announces it.
- **Turning the entity history on by default now that it works.** That is a decision about storage
  growth and about who may read the history, not about a bug, and needs its own record.
- **Treating `HttpOnly` stale cookies by clearing them server-side on any 403.** A refusal that sets
  cookies is a refusal that can be used to log people out from another origin.
- **Resolving through the system resolver and pinning every answer.** Symfony's `resolve` option
  takes one address per host, so pinning the checked set would need a custom transport.

## Reversal cost

- **Encoding and the route pattern: cheap.** Removing them reopens #18.
- **CSRF: cheap.** One condition in the subscriber and the pending cookie; the tests say what it
  protects.
- **Ancestor entries: moderate.** The query and the resolver are a small diff, but once applications
  write entries in the ancestor's class, reverting strands them.
- **Egress: cheap.** `PublicAddressFilter` and the `resolve` option are self-contained.
- **History listener: cheap.** Delete the listener; the history is off by default, so nothing but its
  test depends on it.
- **Admin screens: cheap.** View behaviour only.

## Implemented by

- `frontend/src/api/admin/users.ts`, `groups.ts`, `roles.ts`, `frontend/src/api/auth.ts`,
  `frontend/src/router/index.ts`
- `backend/src/Api/Listener/CsrfDoubleSubmitSubscriber.php`, `backend/src/Api/Account/LoginController.php`,
  `backend/src/Account/Application/TwoFactorChallenge.php`,
  `backend/src/Account/Application/Service/IssueTwoFactorChallengeService.php`
- `backend/src/Acl/Domain/ResourceRef.php`, `AclEntryRepository.php`,
  `backend/src/Acl/Application/PermissionResolver.php`,
  `backend/src/Acl/Infrastructure/Repository/DoctrineAclEntryRepository.php`
- `.github/workflows/scope.yml`
- `backend/src/Platform/Infrastructure/Http/SsrfGuardedHttpClient.php`, `PublicAddressFilter.php`
- `backend/src/Audit/Infrastructure/Auditor/QuotedAuditTableName.php`
- `frontend/src/views/admin/UserDetailView.vue`, `frontend/src/composables/useAsyncAction.ts`
- Tests: `admin-urls.spec.ts`, `router/index.spec.ts`, `UserDetailView.spec.ts`,
  `CsrfNeedsTheTokenWhenACredentialIsPresentTest`, `InheritedEntriesTest`, `PermissionResolverTest`,
  `SsrfGuardedHttpClientTest`, `EntityHistoryRecordsUserChangesTest`, `QuotedAuditTableNameTest`
