# 0039. Protect main with a ruleset of required checks

- **Status:** accepted
- **Date:** 2026-09-28
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0052 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

Until 2026-09-28 the repository lived under the personal account `blackburn2601` on the free
plan. There, private repositories get neither branch protection nor rulesets; the API answers
403. "Never merge while CI is red or has not run" was a convention only, and it failed:
#33 was merged on 2026-09-25 while the Actions quota was exhausted, so no workflow ever ran on
it, including the deploy-smoke checks the PR itself introduced.

The repository now lives in the `edv-wagner` organisation on GitHub Team, where rulesets are
available for private repositories. Two properties of the pipeline shape what the rules can be:

- **Every workflow that reports a check runs on every pull request**, with no `paths` filter.
  A required check that can be skipped by a filter would leave a PR waiting forever.
- **`release-tag.yml` pushes tags, never commits to `main`.** The version tag and the image
  are produced from the merge commit (ADR-0034, ADR-0037), so a rule that forbids direct
  pushes to `main` does not stand in its way.

The project has one developer. A rule that requires an approving review would block every
change, because GitHub does not let an author approve their own pull request.

## Decision

Two repository rulesets, both enforced and without bypass actors. Their definitions are
committed in `.github/rulesets/`.

- **`main`** (the default branch): changes only through a pull request; no deletion, no
  force-push; 15 required status checks from GitHub Actions (every job of `architecture`,
  `ci-backend`, `ci-frontend`, `deploy-smoke`, `docs`, `e2e` and `security`), and the branch
  must be up to date with `main` before merging. No approving review is required.
- **`release tags`** (`refs/tags/v*`): a version tag cannot be moved or deleted. Creating one
  stays allowed, so `release-tag.yml` keeps working.

CodeQL is not required: it skips itself on a private repository without Advanced Security.

## Consequences

### Positive

- A pull request with a red check, or one whose checks never ran, cannot be merged. The #33
  failure mode is closed off by the platform, not by discipline.
- A version always names the same commit. Together with the digest-pinned image (ADR-0037) a
  rollback to `vX.Y.Z` means the same thing next year as it does today.
- The rules are versioned next to the workflows they reference.

### Negative

- "Up to date before merge" means every open PR is re-based and re-run after each merge. With
  several Dependabot PRs open that costs Actions minutes and wall-clock time.
- Renaming a job silently breaks the rule: the old check name stays required and never
  reports, so every PR blocks. A job rename has to update `.github/rulesets/main.json` and the
  live ruleset in the same change.
- No bypass: an emergency fix also waits for the full pipeline (about 15 minutes). An org admin
  can still switch the ruleset to `disabled`, and that step is visible in the ruleset history.
- There is no second pair of eyes. The rule guarantees that the machines have checked a
  change, not that a person has.

## Alternatives rejected and why

- **Classic branch protection.** It does the same for one branch, but it cannot protect tags,
  and its settings cannot be exported and re-applied as one JSON document. Rulesets cover both
  with one mechanism.
- **Require one approving review.** With one developer, every PR would stay blocked, or the
  rule would need a bypass that is used every time and so protects nothing.
- **Require only a few "core" checks.** Deciding which scanner is optional is exactly the
  judgement the rule is meant to take away. `security` catches what the build does not, and
  `deploy smoke` was the check #33 skipped.
- **Admin bypass for pull requests.** It would turn "the checks must pass" back into "the checks
  should pass" for the only person who merges.

## Reversal cost

Cheap. Set either ruleset to `disabled` or delete it under Settings → Rules, and remove
`.github/rulesets/`. No code, data or client depends on it.

## Implemented by

- `.github/rulesets/main.json` — live as ruleset `main` on `edv-wagner/bentley-skeleton`
- `.github/rulesets/release-tags.json` — live as ruleset `release tags`
- Apply a changed file with
  `gh api -X PUT repos/edv-wagner/bentley-skeleton/rulesets/<id> --input .github/rulesets/<file>.json`
