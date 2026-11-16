#!/usr/bin/env python3
"""PreToolUse hook for Edit/Write/MultiEdit: blocks weakening a check to make it go green (ADR-0066).

Input : hook JSON on stdin (.tool_name, .tool_input.file_path, old_string/new_string/edits/content).
Output: exit 0 = allow; exit 2 = block, reason on stderr.
Fails CLOSED on unreadable input or internal errors (settings.json adds "onFailure": "block").
Python 3 standard library only.

What counts as "introducing": the pattern occurs more often in the new text than in the old text
(Edit: old_string -> new_string; MultiEdit: per edit; Write: file on disk -> content). A pure
removal, or moving a line, therefore passes.

Blocked, by file type:
  tests (*.php *.ts *.tsx *.js *.mjs *.cjs *.vue): markTestSkipped, markTestIncomplete, test.skip,
        test.fixme, test.fail, it.skip, describe.skip, xit(, xdescribe(, .only(
  *.php: @phpstan-ignore          *.neon: a PHPStan baseline include (or a new *baseline*.neon)
  .github/workflows|actions *.yml: continue-on-error: true, '|| true', 'if: false'
  playwright.config.*, phpunit.dist.xml / phpunit.xml*: any change of a retries/timeout number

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
    r"|\bxit\(|\bxdescribe\(|\.only\("
)
PHPSTAN_IGNORE_RE = re.compile(r"@phpstan-ignore")
BASELINE_RE = re.compile(r"baseline", re.I)
WORKFLOW_RES = [
    (re.compile(r"continue-on-error:\s*(true|'true'|\"true\"|\$\{\{\s*true\s*\}\})", re.I), "continue-on-error: true"),
    (re.compile(r"\|\|\s*true\b"), "'|| true'"),
    (re.compile(r"\bif:\s*(false|'false'|\"false\"|\$\{\{\s*false\s*\}\})\s*$", re.M), "'if: false'"),
]
NUMBER_RE = re.compile(
    r"""(retries|[A-Za-z]*[Tt]imeout[A-Za-z]*)["']?\s*[:=]\s*["']?[0-9][0-9_*+ ]*"""
)
REASON = (
    "a failing test or check is fixed by making it pass; weakening it (skip, ignore, baseline, retry/timeout bump, "
    "continue-on-error) is Sebastian's decision. Report the failure instead"
)


def count(pattern: re.Pattern[str], text: str) -> int:
    return len(pattern.findall(text))


def numbers(text: str) -> list[str]:
    return sorted(re.sub(r"\s+", "", m.group(0)) for m in NUMBER_RE.finditer(text))


def check_pair(path: str, old: str, new: str) -> str | None:
    norm = path.replace("\\", "/")
    base = norm.rsplit("/", 1)[-1]
    if norm.endswith(CODE_EXT):
        if count(SKIP_RE, new) > count(SKIP_RE, old):
            return "introduces a skipped/focused test (markTestSkipped, test.skip, it.skip, .only(, xit(, ...)"
        if norm.endswith(".php") and count(PHPSTAN_IGNORE_RE, new) > count(PHPSTAN_IGNORE_RE, old):
            return "introduces @phpstan-ignore"
    if base.endswith((".neon", ".neon.dist")) and count(BASELINE_RE, new) > count(BASELINE_RE, old):
        return "introduces a PHPStan baseline"
    if re.search(r"baseline.*\.neon$", base) and not old.strip() and new.strip():
        return "creates a PHPStan baseline file"
    if re.search(r"(^|/)\.github/(workflows|actions)/.+\.ya?ml$", norm):
        for rx, label in WORKFLOW_RES:
            if count(rx, new) > count(rx, old):
                return f"introduces {label} in a workflow"
    if re.match(r"^playwright\.config\.\w+$", base) or re.match(r"^phpunit(\.dist)?\.xml(\.dist)?$", base):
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
        if tool == "MultiEdit" and re.match(r"^(playwright\.config|phpunit)", path.rsplit("/", 1)[-1]):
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
