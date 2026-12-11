# 0047. Admin actions are bounded by the actor's own privileges

- **Status:** accepted
- **Date:** 2026-12-10
- **Deciders:** Sebastian Wagner

Amends ADR-0003 (what a subject-less permission check asks) and ADR-0011 (what the ceiling
covers). Finding IDs below refer to the security review this change answers.

## Context

The permission catalogue deliberately splits administration into narrow permissions:
`group.update`, `group.delete`, `user.update`, `user.delete`, `permission.grant`,
`permission.revoke`. The intent, written into `AssignRoleService`, `SetRolePermissionsService`
and `AclException::cannotGrantWhatYouDoNotHold`, is that none of them is a synonym for
ROLE_SUPER_ADMIN: someone trusted to correct an email address is not thereby trusted to make
anyone an administrator.

That intent held on exactly two routes: attaching permissions to a role, and attaching a role
to a group. Every other route to the same privilege checked only the one permission, so a
holder of any of them could reach a more privileged role or account:

- joining a group that carries ROLE_SUPER_ADMIN, or putting an accomplice in it, with only
  `group.update` (F-9c8faeee3a, F-675c2f99a7);
- assigning ROLE_SUPER_ADMIN, or any role they lacked the permissions of, with only
  `permission.grant`, including to themselves (F-f385aa6234);
- resetting the password, second factor or MFA requirement of a super administrator, and
  receiving the new password, with only `user.update` (F-efebc36f73, F-86233c33ae, F-33a2399598,
  F-56ed8a5a04);
- erasing a super administrator, irreversibly, with only `user.delete` (X-9c6b5a1d7e);
- stripping ROLE_SUPER_ADMIN from every holder, by `permission.revoke`, `group.delete`,
  `group.update` or by suspending the account (F-8212345f0d, F-2b2e908a7b, X-b61b9498dd). Once
  any account exists the bootstrap command refuses to create an administrator, so the last
  super administrator cannot be replaced from inside the application.

Separately, every endpoint that acts on one account by `{id}` was guarded by an
`#[IsGranted('user.update')]` with no subject. A subject-less check asks the resolver "does a
role carry this permission?" and never reads `acl_entry`, so an object-level or class-level deny
on that account was ignored, while the list endpoint honoured it. The same permission therefore
had two answers depending on the endpoint (X-30b166c77d, X-28546face4, F-47c38a7f2d,
X-61d66e594a, X-14bd22b6ae, X-3b042ce522). The cookbook said the opposite of what the resolver
does ("without a subject it is a class-level check").

Finally the admin credential-reset routes accepted the caller's own account, which skips the
current-password check of the self-service route, so a stolen session could be turned into
durable ownership of the account (X-0cccde04b5).

## Decision

Every administrative write is bounded by what the actor themselves hold, enforced in one place
per concern, in the Application layer.

1. **One ceiling.** `PrivilegeCeilingService` (Acl) decides whether an actor holds everything a
   role or an account carries. `refuseRole` and `refusePermissions` are the logic that used to
   live as private copies in `SetGroupRolesService` and `SetRolePermissionsService`, which now
   call it. `refuseTarget` is the same rule for accounts: the target must not be a super
   administrator unless the actor is one, and its class-level permission set (the one the
   administrative profile shows, from `ListClassLevelPermissionsService`) must be contained in
   the actor's. A super administrator is never obstructed.
2. **ROLE_SUPER_ADMIN needs a super administrator.** Conferring it, removing it, or acting on
   an account that holds it requires the actor to be one. This tightens the previous rule on the
   group route, where `permission.grant` sufficed. It has no permission list to compare, so the
   permission comparison cannot express it, and the previous rule made `permission.grant` a
   synonym for it: whoever holds `permission.grant` could attach it to a group they join, or,
   since `AssignRoleService` had no check at all, to themselves.
3. **A last-super-admin guard.** `LastSuperAdminGuardService` refuses a change after which no
   active super administrator would hold the role: revoking the role, removing members from,
   deleting, or removing the role from a group that carries it, suspending or erasing the
   account. It counts the effective set (direct plus through groups) and only accounts that can
   sign in. It does not block changes when there is already no active super administrator.
4. **Routes wired in.** `AssignRoleService` and `RevokeRoleService` apply the ceiling to the
   role; `SetGroupMembersService` applies it to every role of the group when a member joins, and
   to ROLE_SUPER_ADMIN when a member leaves; `SetGroupRolesService` applies it to every role
   wanted and to ROLE_SUPER_ADMIN when it is taken off; `DeleteGroupService` applies it to
   ROLE_SUPER_ADMIN. Each also calls the last-super-admin guard where it can remove a holder.
   `AclFacade::refuseActingOn` and `refuseDeactivatingLastSuperAdmin` expose the account half to
   Account and Audit through the existing facade edge, so no new context edge is added.
5. **Single-account endpoints ask about the account.** `LoadAdministeredUserService` (Account)
   loads the target, asks `AclFacade::isGranted($actor, $permission, $user)` so the full tier
   walk applies, and then the ceiling. A refusal at the object level is "no such account" (404),
   as the list shows it, so a hidden account is not confirmed to exist; a ceiling refusal is
   403. `ResetUserPasswordService`, `AdminResetTwoFactorService`,
   `AdminRequireTwoFactorService`, `ChangeUserStatusService`, `UpdateUserService` and
   `RevokeUserSessionsService` use it; `DescribeUserService` and Audit's `EraseUserService` ask
   the same object-level question for `user.read` and `user.delete`. Suspending and erasing also
   call the last-super-admin guard.
6. **No admin reset on your own account.** The password reset, MFA reset and MFA requirement
   routes refuse `userId === actor` (409), as `ChangeUserStatusService` already did for status.
   The self-service routes ask for the current password and are the right way.
7. **What `#[IsGranted]` without a subject means is documented as it is:** a role-only check
   (INV-19's `null` row). Group and role endpoints keep it, deliberately. The cookbook is
   corrected, and `PermissionResolverTest` pins the three-way semantics.
8. **The installer is the one exception.** `AssignRoleService::makeFirstAdministrator`, reached
   only through `AclFacade::makeAdministrator`, skips the ceiling because there is nobody to
   hold it; its one caller already refuses once any account exists.

## Consequences

### Positive

- A delegated permission is what it says: it covers objects at or below the holder's own level,
  and nothing above. `permission.grant`, `group.update` and `user.update` are no longer ways to
  become, or to depose, a super administrator.
- One ceiling and one guard, each tested once, rather than a rule re-written per service.
  A new route to a role calls the same two methods.
- The list and the item endpoint agree again (INV-19): an entry that hides an account from the
  list hides it from every action on it.
- The lock-out that needs a host console to repair is closed on every route, not only the ones
  somebody remembered.

### Negative

- Behaviour change: a holder of `permission.grant` who is not a super administrator can no
  longer attach ROLE_SUPER_ADMIN to a group, and can only hand out roles whose permissions they
  hold. Anyone who relied on that must be made a super administrator or hold the permissions.
- Revoking, and changing a group, now require holding what the role carries, so a delegated
  administrator cannot clean up roles above their level. That is the intent, but it will read as
  a refusal to someone who could previously do it.
- The ceiling compares class-level permission sets. It does not compare object-level grants,
  group ACL entries, or expiry: an account that holds a narrow object-level grant the actor
  lacks is not "more privileged" by this measure. That is a deliberate limit; the comparison
  that matters here is the one an administrator sees on the profile screen.
- The last-super-admin guard is a pre-check, not a lock. Two administrators removing two
  different holders in the same instant can both pass it. Closing that needs a row lock or a
  serialisable transaction and is not attempted here.
- Account and Audit services now make a few more ACL queries per administrative write. These
  are rare, human-driven requests, and the resolver caches by `acl_version`.
- `AclFacade` gains two methods and its constructor changes (three collaborators in, one
  repository out), which moves the class-level listing into its own service.

## Alternatives rejected and why

- **Require `permission.grant` on every one of these routes instead of comparing.** It removes
  the delegation entirely: a help-desk role that may reset ordinary users' passwords could no
  longer do so without also being able to hand out roles, which is the separation the catalogue
  was built to allow.
- **Reject only ROLE_SUPER_ADMIN and skip the permission comparison.** Simpler, and it covers
  the worst case, but a role that carries `user.delete` or `permission.grant` is
  administrator-equivalent for the thing it carries. The rule that already existed on two routes
  was the comparison, and the point is to extend it, not to invent a weaker one.
- **A Symfony voter on `{id}` with the loaded user as subject.** It would put the ceiling in the
  Api layer, where Audit's erasure and the role routes would need a second copy, and `AclVoter`
  deliberately refuses non-object subjects. The services are the one place all callers pass
  through (console, tests, other contexts).
- **Make the resolver treat a subject-less check as class-level.** That would answer the
  advisory `/me` list and every `#[IsGranted]` on the roles and groups endpoints differently from
  today (INV-19 names this as the bug that once hid class-level grants in the UI). Single
  account endpoints are the ones that act on an object, so they ask about the object instead.
- **Make the guard a database constraint or trigger.** The question spans the user, the role
  and group tables and the account status. A trigger would hide a business rule where the next
  session does not look, and its failure surfaces as a 500.
- **Refuse in `ChangeUserStatusService` etc. with a 403 for object-level denial.** A 403 tells
  a caller that the account exists and is protected; the list already answers "not there".

## Reversal cost

Moderate. The checks are calls in about a dozen services plus two new services and two facade
methods; removing them is deleting those calls. The new refusals are an API contract change
for any client that depended on the old, wider behaviour (the SPA's admin screens show the
same error problem+json; nothing else in the repository depended on it). No data migration.

## Implemented by

- `backend/src/Acl/Application/Service/PrivilegeCeilingService.php`
- `backend/src/Acl/Application/Service/LastSuperAdminGuardService.php`
- `backend/src/Acl/Application/Service/ListClassLevelPermissionsService.php`
- `backend/src/Acl/Application/AclFacade.php`: `refuseActingOn`, `refuseDeactivatingLastSuperAdmin`
- `backend/src/Acl/Application/Service/`: `AssignRoleService`, `RevokeRoleService`,
  `SetGroupMembersService`, `SetGroupRolesService`, `SetRolePermissionsService`,
  `DeleteGroupService`
- `backend/src/Account/Application/Service/LoadAdministeredUserService.php` and the services that
  use it; `DescribeUserService`; `backend/src/Audit/Application/Service/EraseUserService.php`
- Tests: `tests/Functional/Account/AdminActionsAreBoundedByTheActorTest.php`,
  `tests/Functional/Acl/EscalationCeilingTest.php`, `tests/Integration/Acl/LastSuperAdminGuardTest.php`,
  `tests/Unit/Acl/PrivilegeCeilingServiceTest.php`, `tests/Unit/Acl/PermissionResolverTest.php`
- `docs/cookbook/add-permission.md`: the semantics of a subject-less `#[IsGranted]`
