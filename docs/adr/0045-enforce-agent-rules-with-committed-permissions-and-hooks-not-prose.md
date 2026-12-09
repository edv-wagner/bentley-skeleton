# 0045. Enforce agent rules with committed permissions and hooks, not prose

- **Status:** accepted
- **Date:** 2026-11-16
- **Origin:** decided in frische-doku, a project derived from this template (ADR-0068 there), and carried back. Its incidents and dates are that project's.
- **Deciders:** Sebastian Wagner

## Context

AI sessions work in this repository, and the rules for them were prose: `CLAUDE.md`, `AGENTS.md`
and the instructions of the orchestrating tool. Prose is read by the session that happens to
load it and obeyed as far as that session's judgement goes. The one hard stop that did exist, a
`settings.json` with a deny list, was generated per run and handed only to observed headless
runs. An interactive session in the same checkout, or any other tool, got nothing.

The things that must not happen are few and concrete: a remote shell or a copy off the machine,
a push to `main` or a force-push, a tag or a release made by hand (the release label decides the
version on merge, ADR-0034), a merge, a change to the ruleset that holds the required checks
(ADR-0039), reading a secret, destroying the dev database (ADR-0033 guards fixtures and
`db-reset`, but `docker compose down -v` and `make down` bypass it), and, quietly, making a red
check green by weakening it: a skipped test, a `@phpstan-ignore`, a baseline, `continue-on-error`,
a larger retry count.

Claude Code's permission patterns (`Bash(git push *)`) match the text Claude wrote, after
splitting compound commands and stripping a few wrappers. They do not see `bash -c "ssh host"`
through every spelling, `/usr/bin/ssh`, a command built from a variable, `git push origin
HEAD:main` against a rule written for `git push origin main`, or the *content* of an edit.

## Decision

Rules for agent sessions are enforced by committed configuration, not described:

- `.claude/settings.json` carries a `permissions.deny` list (the coarse, prefix-shaped rules),
  `permissions.ask` for scanner allowlists that must not be extended to turn a scan green
  (`.gitleaks.toml`, `.gitleaksignore`, `.trivyignore`, `.npm-audit-ignore`), a deny on editing
  `.github/rulesets/**`, and the hook wiring.
- Three hooks in `bin/claude-guards/` do what patterns cannot:
  `guard_bash.py` (PreToolUse on Bash) parses the command like a shell, checks every command
  substitution, peels wrappers (`bash -c`, `env`, `xargs`, `timeout`, `find -exec`, `eval`, ...)
  and then applies the per-command rules for `ssh/scp/sftp/rsync/sudo`, `git`, `gh`, `docker`
  and `make`, plus a scan for secret paths;
  `guard_edit.py` (PreToolUse on Edit/Write/MultiEdit) compares old and new text and refuses to
  introduce a skip, a suppression, an ignore or baseline, a lowered PHPStan level, a tolerated failure or
  a changed retry/timeout number (a raised or removed `timeout-minutes` in a workflow; lowering or adding one is fine);
  `check_edited.py` (PostToolUse) runs a sub-second syntax check (PHP only when `php` is installed on the host) and reminds the agent when a file
  on `bin/require-adr`'s sensitive list changed.
- The Bash hook is wired to the `Bash` and the `Monitor` tool (both run shell commands). It lets an
  agent answer and resolve review threads (`gh api .../comments/<id>/replies`, the GraphQL
  mutations `resolveReviewThread`, `unresolveReviewThread`, `addPullRequestReviewThreadReply`,
  `addComment`); every other GraphQL mutation, and a query read from a file, is refused.
- The guards protect themselves in the shell as well as through the `Edit` deny: redirects, `tee`,
  `sed -i`, `cp`, `mv`, `rm`, `git checkout` and the like on `.claude/settings.json` and
  `bin/claude-guards/` are refused, reading is not. `cd bin/claude-guards && sed -i ...` is not
  caught (relative paths are not resolved against the working directory).
- A block is an exit code 2 with a one-line reason that says what to do instead. The agent's
  instruction is to report a block, not to work around it. A human runs the command in their own
  shell.
- `bin/claude-guards/test_guards.py` (`make guards-test`) is the specification: every rule, at
  least three evasion spellings per rule, and every command that must keep working.

Project settings with allow rules and hooks take effect only after Claude Code's workspace trust
dialog has been accepted for the checkout.

`docker compose down -v` and `make down` / `make restart` are refused for the default compose
project (`bentley`, the `name:` in `compose.yaml`). A project named by `-p`,
`--project-name` or `COMPOSE_PROJECT_NAME` stays allowed; that is what ticket sessions use.

### Why the hooks live in `bin/`, not in `.claude/hooks/`

`.claude/` is a protected path for non-interactive agent sessions: the harness refuses writes
there. That is the right property for a guard, because an agent cannot edit its own guard by
accident or in a hurry to get unstuck. A human, or the orchestrator, edits `.claude/settings.json`.
The scripts follow the repository convention for tooling (`bin/require-adr`, `bin/check-doc-links`)
and are covered by a self-protection deny added to the settings last.

### Why Python and not bash

The first design was bash plus `jq`. Parsing shell in bash needs a hand-written lexer, which is
long and hard to read, and `jq` is one more dependency. Python 3 is present wherever the project
is developed, `shlex` and `re` do most of the lexing, and a table-driven test in the same language
is short. The scripts use the standard library only.

## Consequences

### Positive

- Every Claude Code session in a trusted checkout is bound by the same rules, interactive or not.
- The common honest mistakes and the lazy workarounds (`bash -c`, absolute paths, `HEAD:main`,
  `--no-verify`, "just skip this flaky test") fail immediately, with the fix in the message.
- The rules are a table that is run, not a paragraph that is read. A rule that stops firing is a
  red test.
- The table runs in CI: `make guards-test` is part of `make check`, and the `docs` workflow runs it
  as a step of the already required `links` job. A new required check would only exist once the
  ruleset is updated (ADR-0039), a step in an existing job does not need that.

### Negative

- **It is a seatbelt, not a sandbox.** An agent determined to get around it can: `base64 | bash`
  is caught only as "a shell reading stdin", but `python3 -c`, a script file the agent wrote
  first, a symlink, or a path assembled with a glob are not. Real isolation is a container or a
  sandbox, and this ADR does not claim to be one.
- A false positive costs a round trip: the agent reports the block and a human runs the command.
  The secret scan blocks any command that merely names `.env` (except `ls`, `test`, `make`, a few
  read-only `git` subcommands). Rules are meant to be fixed when they are wrong, not worked around.
- The compose project rule keys on the project name, not on what is in the database. Someone who
  points a non-default project at the dev database is not caught.
- One more directory to maintain. Its test runs in every CI run, so a rule change that breaks a
  case fails the pull request. The test also starts the hook command lines from
  `.claude/settings.json`; what it cannot reach is Claude Code itself (whether `onFailure` is
  honoured), which the `claude -p` probe in the pull request covered once.

## Alternatives rejected and why

- **Prose only (CLAUDE.md, AGENTS.md).** What we had. It depends on the session loading and
  following it; the day it does not is the day it matters.
- **Per-run settings only.** Binds exactly the runs someone remembered to configure and none of
  the interactive ones. The settings are the same file for everybody once committed.
- **Permission patterns only, no hooks.** The patterns match the written text. They cannot see an
  absolute path to a binary, a wrapper that is not on the stripped list, a refspec spelled
  differently, or the content of an edit; the guards that matter here are of that kind.
- **Detecting it in CI after the fact.** Too late for the actions that cannot be undone: a push
  to `main`, a tag, a deleted volume, a leaked secret. CI also cannot see a skipped test that was
  never pushed. CI remains the net under this seatbelt, not a replacement.
- **Hooks in `.claude/hooks/`.** The natural place, and unreachable for non-interactive agents,
  which is what a protected path means. Putting them there would also let a session that can
  edit its own guard disable it.
- **Hooks in bash with `jq`.** See above: a hand-written shell lexer in bash, and a dependency.
- **A container or sandbox for agent sessions.** The real answer to "determined agent", and
  compatible with this. It is a larger change to how sessions are started, not something a
  repository file can provide.

## Reversal cost

Cheap. Delete `bin/claude-guards/`, the `guards-test` target and the `.claude/settings.json`
entries. Nothing in the application or the API depends on it.

## Implemented by

- `bin/claude-guards/guard_bash.py`, `guard_edit.py`, `check_edited.py`, `test_guards.py`
- `.claude/settings.json` (deny, ask, hook wiring)
- `Makefile`: `guards-test`
- `CLAUDE.md` and `AGENTS.md`: "Guardrails for agent sessions"
