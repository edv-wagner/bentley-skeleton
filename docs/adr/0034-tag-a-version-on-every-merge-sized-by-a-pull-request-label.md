# 0034. Tag a version on every merge, sized by a pull request label

- **Status:** accepted
- **Date:** 2026-09-23
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0046 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

The repository had no tags at all. `docs/OPERATIONS.md` tells an operator to roll back by
deploying a previous image digest — a 64-character string that says nothing about what is in
it. "Which version is on production, and what changed since the one before it?" had no answer
that did not involve reading the commit log.

Two facts shape the solution:

- **Commit messages here are prose, not Conventional Commits.** They explain why a change was
  made, in paragraphs. Deriving a version bump from `feat:` / `fix:` prefixes would mean
  changing how every commit in this repository is written, in service of a machine.
- **`frontend/package.json` carries `0.1.0`**, which nothing reads and nothing updates. It is
  not a version of the product; it is a leftover from `npm init`.

## Decision

Every pull request merged into `main` is tagged by
`.github/workflows/release-tag.yml`. The bump is `patch` unless the pull request carries a
`release:minor` or `release:major` label; the largest label present wins.

The tag is annotated, names the merge commit, and is the only thing the workflow does. No
GitHub Release, no changelog file, no version written back into `package.json` — those are
additions that can be made later without redoing this.

## Consequences

### Positive

- Every state that ever reached `main` has a name, and a rollback can be described in words
  rather than in a digest.
- The decision about the size of a change is made on the pull request, by a person, before
  the merge — visible in review and correctable until the moment it lands.
- Nothing is imposed on commit messages, so the narrative style survives.
- Unlabelled means patch, so the common case costs nothing. The two cases that deserve
  thought are exactly the two that require an action.

### Negative

- A label forgotten on a breaking change produces a patch version that lies. The label is
  reviewable, but nothing enforces it; if that turns out to bite, a required label check on
  the pull request is the next step, not a different scheme.
- `contents: write` is the first elevated permission in this repository's workflows. It is
  scoped to this one job, which pushes a tag and writes to no branch.
- With tag protection enabled, `github-actions[bot]` has to be allowed to create tags, which
  is a setting in the GitHub UI that no file in the repository can state. Recorded in
  `docs/OPERATIONS.md` next to the branch protection rules that have the same problem.
- Versions and the deployed image are still linked only by convention: the workflow tags the
  commit, it does not build or push an image.

## Alternatives rejected and why

- **Conventional Commits.** Would compute the version from the commit history with no label
  and no human step, and would require rewriting how commits are written here. The commit
  style is load-bearing in this repository — it is where the reasoning lives — and bending it
  to a parser is the wrong trade.
- **Always patch, larger jumps by hand.** Simple, and the version then says nothing: `v0.1.47`
  gives an operator no signal about whether a deploy needs attention. The one thing a version
  is for is the thing it would not do.
- **Calendar versions (`v2026.09.23.1`).** No labels, no arguments about major versus minor —
  and no statement about compatibility either, which is what a reader wants when deciding
  whether a rollback is safe.
- **`release-please` or a similar action.** Brings changelog generation and release pull
  requests, and with them a third-party action in a privileged job and a workflow nobody here
  has a reason to learn yet. The shell in this workflow is twenty lines and every line is
  readable.
- **Tagging on push to `main` instead of on merge.** The label lives on the pull request;
  a push event no longer has it.

## Reversal cost

Cheap. Delete the workflow. Existing tags stay valid and can keep being created by hand.

## Implemented by

- `.github/workflows/release-tag.yml`
- `docs/OPERATIONS.md` — "Versions and releases", including the tag-protection caveat
