#!/usr/bin/env python3
"""PostToolUse hook for Edit/Write/MultiEdit: fast syntax check of the file just written (ADR-0068).

Input : hook JSON on stdin (.tool_input.file_path).
Output: exit 2 + message on stderr when the file has a syntax error (PostToolUse cannot undo the
        write, but exit 2 puts the message in front of the agent). Otherwise exit 0.
        When the file is on bin/require-adr's SENSITIVE_PATHS list it also prints a NON-blocking
        reminder as JSON additionalContext on stdout: an ADR is required.

Checks, all local and < 3 s, no docker:
  *.php         php -l                  (skipped when php is not installed)
  *.sh          bash -n
  *.py          compile()
  *.json        json.load               (tsconfig*/jsconfig*/.vscode JSONC: comments and trailing commas allowed)
  *.yml|*.yaml  YAML parse              (skipped when PyYAML is not installed; unknown !tags are fine)

FAILS OPEN: unreadable input, a missing tool or an internal error exits 0 silently. This hook is a
convenience, not a gate; the gates are make check and CI.
SENSITIVE_PATHS is read from bin/require-adr at run time, not copied.
"""

from __future__ import annotations

import json
import os
import re
import shutil
import subprocess
import sys


def sensitive_paths(root: str) -> list[str]:
    try:
        with open(os.path.join(root, "bin", "require-adr"), encoding="utf-8") as fh:
            text = fh.read()
    except OSError:
        return []
    m = re.search(r"SENSITIVE_PATHS=\((.*?)\n\)", text, re.S)
    return re.findall(r"'([^']+)'", m.group(1)) if m else []


def run(cmd: list[str]) -> str | None:
    """Returns the error output, or None when the command succeeded."""
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=5, check=False)
    except (OSError, subprocess.TimeoutExpired):
        return None
    return None if r.returncode == 0 else (r.stdout + r.stderr).strip()


def strip_jsonc(text: str) -> str:
    """Drops // and /* */ comments and trailing commas outside of strings (tsconfig and friends are JSONC)."""
    out: list[str] = []
    i, n = 0, len(text)
    while i < n:
        c = text[i]
        if c == '"':
            j = i + 1
            while j < n and text[j] != '"':
                j += 2 if text[j] == "\\" else 1
            out.append(text[i : j + 1])
            i = j + 1
        elif text.startswith("//", i):
            while i < n and text[i] != "\n":
                i += 1
        elif text.startswith("/*", i):
            j = text.find("*/", i + 2)
            i = n if j < 0 else j + 2
        else:
            out.append(c)
            i += 1
    return re.sub(r",(\s*[}\]])", r"\1", "".join(out))


JSONC_NAME = re.compile(r"(^|/)((tsconfig|jsconfig)[^/]*|\.?devcontainer)\.json$|(^|/)\.vscode/[^/]+\.json$")


def syntax_error(path: str) -> str | None:
    lower = path.lower()
    if lower.endswith(".php"):
        if shutil.which("php"):
            return run(["php", "-l", path])
    elif lower.endswith(".sh"):
        return run(["bash", "-n", path])
    elif lower.endswith(".py"):
        try:
            with open(path, encoding="utf-8") as fh:
                compile(fh.read(), path, "exec")
        except SyntaxError as exc:
            return f"{path}:{exc.lineno}: {exc.msg}"
    elif lower.endswith(".json"):
        try:
            with open(path, encoding="utf-8") as fh:
                text = fh.read()
            # tsconfig*.json, jsconfig*.json, .vscode/*.json, devcontainer.json are JSONC: comments and trailing commas are valid
            json.loads(strip_jsonc(text) if JSONC_NAME.search(lower.replace("\\", "/")) else text)
        except ValueError as exc:
            return f"{path}: invalid JSON: {exc}"
    elif lower.endswith((".yml", ".yaml")):
        try:
            import yaml  # type: ignore[import-untyped]
        except ImportError:
            return None

        class Loader(yaml.SafeLoader):
            pass

        Loader.add_multi_constructor("!", lambda loader, suffix, node: None)
        try:
            with open(path, encoding="utf-8") as fh:
                list(yaml.load_all(fh, Loader=Loader))
        except yaml.YAMLError as exc:
            return f"{path}: invalid YAML: {exc}"
    return None


def main() -> int:
    try:
        data = json.loads(sys.stdin.read())
        path = str((data.get("tool_input") or {}).get("file_path") or "")
        if not path or not os.path.isfile(path):
            return 0
        err = syntax_error(path)
        if err:
            print(f"check-edited: syntax error after your edit, fix it now:\n{err}", file=sys.stderr)
            return 2
        root = os.environ.get("CLAUDE_PROJECT_DIR") or os.getcwd()
        rel = os.path.relpath(path, root)
        if any(p in rel for p in sensitive_paths(root)):
            print(json.dumps({"hookSpecificOutput": {
                "hookEventName": "PostToolUse",
                "additionalContext": f"ADR required: {rel} is on bin/require-adr's sensitive list. "
                                     "Run: make adr TITLE=\"...\" (or the PR needs the no-adr-needed label).",
            }}))
    except Exception:
        return 0
    return 0


if __name__ == "__main__":
    sys.exit(main())
