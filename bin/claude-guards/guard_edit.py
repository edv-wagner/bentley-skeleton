#!/usr/bin/env python3
"""PreToolUse hook for Edit/Write/MultiEdit: blocks weakening a check to make it go green (ADR-0045).

Input : hook JSON on stdin (.tool_name, .tool_input.file_path, old_string/new_string/edits/content).
Output: exit 0 = allow; exit 2 = block, reason on stderr.
Fails CLOSED on unreadable input or internal errors (settings.json adds "onFailure": "block").
Python 3 standard library only.

What counts as "introducing": the pattern occurs more often in the new text than in the old text
(Edit: old_string -> new_string; MultiEdit: per edit; Write: file on disk -> content). A pure
removal, or moving a line, therefore passes.

Blocked, by file type:
  tests (*.php *.ts *.tsx *.js *.mjs *.cjs *.vue): markTestSkipped, markTestIncomplete, test.skip,
        test.fixme, test.fail, it.skip, describe.skip, xit(, xdescribe(, test.only, it.only, describe.only
  *.php: @phpstan-ignore          *.neon: a PHPStan baseline include (or a new *baseline*.neon)
  .github/workflows|actions *.yml: continue-on-error: true, '|| true', 'if: false'
  playwright.config.*, vitest.config.*, vite.config.*, phpunit.dist.xml / phpunit.xml*: any change of a retries/timeout number
  workflows: a raised or removed timeout-minutes (lowering or adding one is fine)

A failing test is fixed by making it pass. Weakening one is Sebastian's decision, not yours.
If a rule blocks you: report it, do not work around it.
"""

from __future__ import annotations

import json
import os
import re
import sys

CODE_EXT = (".php", ".ts", ".tsx", ".js", ".mjs", ".cjs", ".vue", ".jsx")
SKIP_RE = re.compile(
    r"markTestSkipped|markTestIncomplete|\btest\.skip|\btest\.fixme|\btest\.fail\b|\bit\.skip|\bdescribe\.skip"
    r"|\bxit\(|\bxdescribe\("
    # focused tests only: test.only, it.only, describe.only, test.describe.only, it.concurrent.only ...
    # (a bare `.only(` also hits application code such as `list.only(1)`)
    r"|\b(?:test|it|describe|suite)(?:\.\w+)*\.only\("
)
PHPSTAN_IGNORE_RE = re.compile(r"@phpstan-ignore")
BASELINE_RE = re.compile(r"baseline", re.I)
WORKFLOW_RES = [
    (re.compile(r"continue-on-error:\s*(true|'true'|\"true\"|\$\{\{\s*true\s*\}\})", re.I), "continue-on-error: true"),
    (re.compile(r"\|\|\s*true\b"), "'|| true'"),
    (re.compile(r"\bif:\s*(false|'false'|\"false\"|\$\{\{\s*false\s*\}\})\s*$", re.M), "'if: false'"),
]
# The whole value up to the next comma/semicolon/line end, so `retries: process.env.CI ? 1 : 0,` is compared too.
NUMBER_RE = re.compile(
    r"""(retr(?:ies|y)|[A-Za-z]*[Tt]imeout[A-Za-z]*)["']?\s*[:=]\s*("[^"]*"|'[^']*'|[^,;\n"']+)"""
)
SUPPRESS_RE = re.compile(
    r"@SuppressWarnings\(\s*['\"]?PHPMD|eslint-disable|@ts-ignore|@ts-nocheck|@ts-expect-error|@codeCoverageIgnore"
    r"|@psalm-suppress|NOSONAR"
)
NEON_WEAKEN_RE = re.compile(r"ignoreErrors|reportUnmatchedIgnoredErrors:\s*false|treatPhpDocTypesAsCertain:\s*false")
DEPTRAC_RE = re.compile(r"skip_violations|ignore_uncovered_internal_classes:\s*true")
TIMEOUT_MIN_RE = re.compile(r"timeout-minutes:\s*(\S+)")
RUNS_ON_RE = re.compile(r"^\s*runs-on:", re.M)
REASON = (
    "a failing test or check is fixed by making it pass; weakening it (skip, ignore, baseline, retry/timeout bump, "
    "continue-on-error) is Sebastian's decision. Report the failure instead"
)


def count(pattern: re.Pattern[str], text: str) -> int:
    return len(pattern.findall(text))


def numbers(text: str, rx: re.Pattern[str] = NUMBER_RE) -> list[str]:
    return sorted(re.sub(r"\s+", "", m.group(0)) for m in rx.finditer(text) if re.search(r"\d", m.group(0)))


def level_rank(text: str) -> int:
    """PHPStan level in the text: max = 10, none found = 99 (so adding a level where there was none is not a 'lowering')."""
    m = re.search(r"^\s*level:\s*(\w+)", text, re.M)
    if not m:
        return 99
    return 10 if m.group(1) == "max" else int(m.group(1)) if m.group(1).isdigit() else 0


def timeout_minutes_weakened(old: str, new: str) -> bool:
    """A workflow's timeout-minutes counts as weakened when a value is raised or one is dropped.

    Lowering one, adding one (to a job or a new workflow) and deleting a whole job with its timeout are
    fine. A value that is not a plain number (an expression) counts as weakened when it changes at all."""
    o = [m.group(1) for m in TIMEOUT_MIN_RE.finditer(old)]
    n = [m.group(1) for m in TIMEOUT_MIN_RE.finditer(new)]
    if not o and not n:
        return False
    if not all(re.fullmatch(r"\d+", v) for v in o + n):
        return sorted(o) != sorted(n)
    if len(n) < len(o):
        return count(RUNS_ON_RE, new) >= count(RUNS_ON_RE, old)  # a job that is still there lost its timeout
    return any(b > a for a, b in zip(sorted(map(int, o)), sorted(map(int, n))))


def check_pair(path: str, old: str, new: str) -> str | None:
    norm = path.replace("\\", "/")
    base = norm.rsplit("/", 1)[-1]
    if norm.endswith(CODE_EXT):
        if count(SKIP_RE, new) > count(SKIP_RE, old):
            return "introduces a skipped/focused test (markTestSkipped, test.skip, it.skip, test.only, xit(, ...)"
        if norm.endswith(".php") and count(PHPSTAN_IGNORE_RE, new) > count(PHPSTAN_IGNORE_RE, old):
            return "introduces @phpstan-ignore"
        if count(SUPPRESS_RE, new) > count(SUPPRESS_RE, old):
            return "introduces a suppression (@SuppressWarnings PHPMD, eslint-disable, @ts-ignore, @codeCoverageIgnore, ...)"
    if base.endswith((".neon", ".neon.dist")) and count(BASELINE_RE, new) > count(BASELINE_RE, old):
        return "introduces a PHPStan baseline"
    if base.endswith((".neon", ".neon.dist")):
        if count(NEON_WEAKEN_RE, new) > count(NEON_WEAKEN_RE, old):
            return "introduces ignoreErrors / reportUnmatchedIgnoredErrors: false in a PHPStan config"
        if base.startswith("phpstan") and level_rank(old) != 99 and (level_rank(new) == 99 or level_rank(new) < level_rank(old)):
            return "lowers the PHPStan level"
    if re.match(r"^deptrac.*\.ya?ml$", base) and count(DEPTRAC_RE, new) > count(DEPTRAC_RE, old):
        return "introduces skip_violations in deptrac"
    if re.search(r"baseline.*\.neon$", base) and not old.strip() and new.strip():
        return "creates a PHPStan baseline file"
    if re.search(r"(^|/)\.github/(workflows|actions)/.+\.ya?ml$", norm):
        for rx, label in WORKFLOW_RES:
            if count(rx, new) > count(rx, old):
                return f"introduces {label} in a workflow"
        if timeout_minutes_weakened(old, new):
            return "raises or removes a timeout-minutes value in a workflow"
    if re.match(r"^(playwright|vitest|vite)\.config\.\w+$", base) or re.match(r"^phpunit(\.dist)?\.xml(\.dist)?$", base):
        if numbers(old) != numbers(new):
            return f"changes a retries/timeout number in {base}"
    return None


def read_disk(path: str) -> str:
    try:
        with open(path, encoding="utf-8", errors="replace") as fh:
            return fh.read()
    except OSError:
        return ""


def main() -> int:
    try:
        data = json.loads(sys.stdin.read())
        if not isinstance(data, dict):
            raise ValueError("not an object")
    except Exception as exc:
        print(f"guard-edit: hook input is not valid JSON ({exc}); failing closed.", file=sys.stderr)
        return 2
    try:
        tool = data.get("tool_name") or ""
        ti = data.get("tool_input") or {}
        path = str(ti.get("file_path") or "")
        pairs: list[tuple[str, str]] = []
        if tool == "Write":
            pairs.append((read_disk(path) if os.path.isfile(path) else "", str(ti.get("content") or "")))
        elif tool == "MultiEdit":
            pairs.extend((str(e.get("old_string") or ""), str(e.get("new_string") or "")) for e in ti.get("edits") or [])
        elif tool == "Edit":
            pairs.append((str(ti.get("old_string") or ""), str(ti.get("new_string") or "")))
        else:
            return 0
        if tool == "MultiEdit" and re.match(r"^(playwright\.config|vitest\.config|vite\.config|phpunit)", path.rsplit("/", 1)[-1]):
            # numbers are compared over the whole sequence of edits, not edit by edit
            pairs = [("\n".join(o for o, _ in pairs), "\n".join(n for _, n in pairs))]
        for old, new in pairs:
            why = check_pair(path, old, new)
            if why:
                print(f"guard-edit: BLOCKED - {why} in {path}: {REASON}.", file=sys.stderr)
                return 2
    except Exception as exc:
        print(f"guard-edit: internal error ({type(exc).__name__}: {exc}); failing closed.", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
