# 0037. Publish a digest-pinned image from the release-tag workflow

- **Status:** accepted
- **Date:** 2026-09-23
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0049 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

`docs/OPERATIONS.md` told an operator to deploy with

```
export APP_IMAGE=ghcr.io/OWNER/bentley-skeleton@sha256:<digest>
```

and nothing in the repository ever produced that image. `OWNER` was a literal placeholder. The
only production build, in `security.yml`, runs with `push: false` — it is loaded into the
runner, scanned and discarded. ADR-0034 gave every merge a version tag, and those tags pointed
at nothing shippable.

## Decision

A `publish` job in `.github/workflows/release-tag.yml`, `needs: tag`, builds `--target runtime`
and pushes to GHCR under the version tag the same run just created, then writes the digest into
the job summary as the literal `APP_IMAGE=…` line an operator copies.

`bin/install prod --version vX.Y.Z` resolves that tag to a digest through the registry and pins
the digest.

## Consequences

### Positive

- "Every merge is tagged" and "every tag has an image" become the same fact, established in one
  run. There is no second trigger to go wrong and no window where a tag exists without an image.
- The digest is recorded where the person deploying will look, rather than requiring them to
  know that `docker buildx imagetools inspect` exists.
- `bin/install` resolves the digest from the **registry**, not the GitHub API, so a deploy host
  needs Docker and network to GHCR — no `gh`, no token, no API rate limit.

### Negative

- Every merge now builds and pushes an image, which costs minutes of CI and registry storage
  even for a documentation-only change. Acceptable while merges are counted per day; if that
  changes, the trigger is one `if:` away from being narrowed.
- `concurrency` had to move from the workflow onto the `tag` job. At workflow level the image
  build would serialise tagging, and a second merge would wait minutes behind an image it does
  not care about. Tagging still cannot overlap with itself, which is the property that mattered.
- The image is pushed before it is scanned. `security.yml` scans the same build on the pull
  request that produced it, so a HIGH finding blocks the merge rather than the publish — but an
  advisory published in the hours between the two leaves a blob in the registry that nobody
  blessed. Nothing references it; `bin/install` pins what the operator asks for by version.

## Alternatives rejected and why

- **A separate workflow on `on: push: tags`.** It would never run. A tag pushed with
  `GITHUB_TOKEN` does not trigger workflows — the rule exists to stop automation recursing —
  and `release-tag.yml` pushes its tags with exactly that token.
- **A Personal Access Token or a GitHub App, so the tag push counts as a human's.** That adds a
  long-lived credential with write access to a repository that pins every action by SHA and
  keeps `contents: write` to one job. A supply-chain control traded for a trigger.
- **`workflow_run` on the tag workflow's completion.** It always executes the default branch's
  copy of the file, so the pull request that changes the publish job cannot test it — and it
  would have to re-derive which tag it is publishing.
- **Building the image on the deploy host.** No registry needed, and no guarantee that two
  hosts run the same bytes. It also contradicts `compose.prod.yaml`, which resets `build` to
  null precisely so that what runs is what was built and scanned.

## What the first run taught

The first publish failed while **exporting** the build cache — "failed to reserve cache" — and
took the push down with it. The result was the one state this ADR exists to prevent: `v0.1.6`
tagged, no image behind it. Two causes, both addressed:

- Three workflows now build this image (scan, rehearsal, publish) and all wrote to the default
  GitHub Actions cache scope, so two of them writing at once contend for the same entry. Each
  has its own scope now.
- A cache is an optimisation; a publish is not. `ignore-error=true` on the cache export means a
  busy or full cache backend costs a slower build instead of a missing image.

`v0.1.6` stays tagged without an image. Retagging it would mean building the same commit later
and calling the result the same version, which is the kind of quiet lie digest pinning exists
to prevent — the next merge produces the next version, and the gap is visible.

## Reversal cost

Cheap. Delete the `publish` job. Images already pushed stay valid and deployable; `bin/install
prod --image` accepts any digest-pinned reference, including one built by hand.

## Implemented by

- `.github/workflows/release-tag.yml` — the `publish` job, and `concurrency` moved onto `tag`
- `bin/generate-env --placeholder` — see ADR-0038 for why the published image must not carry
  generated secrets
- `bin/install` — `--version` resolves a tag to a digest and refuses anything mutable
