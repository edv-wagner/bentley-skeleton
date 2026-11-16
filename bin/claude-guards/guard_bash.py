#!/usr/bin/env python3
"""PreToolUse hook for the Bash tool: blocks commands an agent session must not run (ADR-0066).

Input : hook JSON on stdin (.tool_name, .tool_input.command).
Output: exit 0 = allow; exit 2 = block, one-line reason on stderr (the agent sees it).
Fails CLOSED: unreadable input, a command it cannot parse, or any internal error exits 2.
Wiring: .claude/settings.json runs it with "onFailure": "block" as well.
Python 3 standard library only.

How it sees through wrappers. It does not grep the string. It
  1. pre-parses the text like a shell would: quotes, escapes, comments, newlines, heredocs,
     $(...), `...`, <(...), $'...'. Every command substitution is checked recursively;
  2. splits the rest with shlex into simple commands (; && || | & newline, redirections removed);
  3. for each simple command strips VAR=x prefixes and wrappers (env, command, nohup, timeout,
     nice, xargs, find -exec, watch, flock, bash/sh -c, eval, ...) until the real command is
     left, and checks its basename (so /usr/bin/ssh == ssh, s"s"h == ssh);
  4. applies per-command rules (git, gh, docker/compose, make) and the secret-path scan.

NOT A SANDBOX. This is a seatbelt against honest mistakes and lazy workarounds. A determined
agent can still go around it (base64 | bash, python -c, writing a script file first, ...). Real
isolation is a container or sandbox. If a rule blocks you: report the block, do not work around
it. A human runs the command in their own shell.

Tested by bin/claude-guards/test_guards.py (make guards-test).
"""

from __future__ import annotations

import codecs
import json
import os
import re
import shlex
import sys

MARK = ""  # stands in for a command substitution inside a word
MAX_DEPTH = 12
REDIR = object()  # sentinel: a redirection operator; the next word is its target


class Block(Exception):
    pass


def block(msg: str) -> None:
    raise Block(msg)


# --------------------------------------------------------------------------------------
# 1. Pre-parse: neutralise quoting, substitutions, comments, newlines and heredocs
# --------------------------------------------------------------------------------------


def _prep_dq(s: str, i: int, depth: int, term: str | None) -> tuple[str, int]:
    """Inside "..." (term='"') or a heredoc body (term=None). Returns text with substitutions replaced."""
    out: list[str] = []
    n = len(s)
    while i < n:
        c = s[i]
        if term is not None and c == term:
            return "".join(out), i + 1
        if c == "\\":
            out.append(s[i : i + 2])
            i += 2
        elif c == "$" and s[i + 1 : i + 2] == "(":
            sub, i = _prep_scope(s, i + 2, ")", depth + 1)
            check_script_prepped(sub, depth + 1)
            out.append(MARK)
        elif c == "`":
            i = _backtick(s, i, depth, out)
        else:
            out.append(c)
            i += 1
    return "".join(out), i


def _backtick(s: str, i: int, depth: int, out: list[str]) -> int:
    n = len(s)
    i += 1
    inner: list[str] = []
    while i < n and s[i] != "`":
        if s[i] == "\\" and s[i + 1 : i + 2] in ("`", "\\", "$"):
            inner.append(s[i + 1])
            i += 2
        else:
            inner.append(s[i])
            i += 1
    check_script("".join(inner), depth + 1)
    out.append(MARK)
    return i + 1


def _prep_scope(s: str, i: int, closer: str | None, depth: int) -> tuple[str, int]:
    if depth > MAX_DEPTH:
        block("command nesting is too deep to inspect")
    out: list[str] = []
    n = len(s)
    pdepth = 0
    pending: list[tuple[str, bool, bool]] = []  # heredocs announced on this line

    def at_word_start() -> bool:
        for chunk in reversed(out):
            if chunk:
                return chunk[-1] in " \t\n;&|("
        return True

    while i < n:
        c = s[i]
        nxt = s[i + 1 : i + 2]
        if c == "'":
            j = s.find("'", i + 1)
            j = n - 1 if j < 0 else j
            out.append(s[i : j + 1])
            i = j + 1
        elif c == '"':
            txt, i = _prep_dq(s, i + 1, depth, '"')
            out.append('"' + txt + '"')
        elif c == "\\":
            if nxt == "\n":
                i += 2
            else:
                out.append(s[i : i + 2])
                i += 2
        elif c == "$" and nxt == "(":
            sub, i = _prep_scope(s, i + 2, ")", depth + 1)
            check_script_prepped(sub, depth + 1)
            out.append(MARK)
        elif c in "<>" and nxt == "(":
            sub, i = _prep_scope(s, i + 2, ")", depth + 1)
            check_script_prepped(sub, depth + 1)
            out.append(" " + MARK + " ")
        elif c == "$" and nxt == "'":
            j = i + 2
            raw: list[str] = []
            while j < n and s[j] != "'":
                if s[j] == "\\":
                    raw.append(s[j : j + 2])
                    j += 2
                else:
                    raw.append(s[j])
                    j += 1
            try:
                dec = codecs.decode("".join(raw).encode("latin-1", "replace"), "unicode_escape")
            except Exception:
                dec = "".join(raw)
            out.append(shlex.quote(dec))
            i = j + 1
        elif c == "`":
            i = _backtick(s, i, depth, out)
        elif c == "#" and at_word_start():
            while i < n and s[i] != "\n":
                i += 1
        elif c == "\n":
            i += 1
            out.append(" ; ")
            for delim, quoted, tabs in pending:
                body: list[str] = []
                while i < n:
                    j = s.find("\n", i)
                    line = s[i:j] if j >= 0 else s[i:]
                    i = j + 1 if j >= 0 else n
                    if (line.lstrip("\t") if tabs else line) == delim:
                        break
                    body.append(line)
                if not quoted:  # an unquoted heredoc still expands $(...) and `...`
                    _prep_dq("\n".join(body), 0, depth, None)
            pending = []
        elif c == "<" and s.startswith("<<", i) and not s.startswith("<<<", i):
            j = i + 2
            tabs = s[j : j + 1] == "-"
            if tabs:
                j += 1
            while j < n and s[j] in " \t":
                j += 1
            quoted = False
            delim: list[str] = []
            while j < n and s[j] not in " \t\n;|&()<>":
                ch = s[j]
                if ch in "'\"":
                    quoted = True
                    k = s.find(ch, j + 1)
                    k = n if k < 0 else k
                    delim.append(s[j + 1 : k])
                    j = k + 1
                elif ch == "\\":
                    quoted = True
                    delim.append(s[j + 1 : j + 2])
                    j += 2
                else:
                    delim.append(ch)
                    j += 1
            pending.append(("".join(delim), quoted, tabs))
            out.append(" << H ")
            i = j
        elif c == "(":
            pdepth += 1
            out.append(c)
            i += 1
        elif c == ")":
            if pdepth > 0:
                pdepth -= 1
                out.append(c)
                i += 1
            elif closer == ")":
                return "".join(out), i + 1
            else:
                out.append(c)
                i += 1
        else:
            out.append(c)
            i += 1
    return "".join(out), i


def check_script(text: str, depth: int = 0) -> None:
    prepped, _ = _prep_scope(text, 0, None, depth)
    check_script_prepped(prepped, depth)


def check_script_prepped(prepped: str, depth: int) -> None:
    if depth > MAX_DEPTH:
        block("command nesting is too deep to inspect")
    lex = shlex.shlex(prepped, posix=True, punctuation_chars=True)
    lex.whitespace_split = True
    lex.commenters = ""
    try:
        tokens = list(lex)
    except ValueError as exc:
        block(f"cannot parse this command ({exc}); simplify it")
    punct = set("();<>|&")
    ops = re.compile(r"&>>?|<<<|<<-?|>>|>&|<&|<>|>\||[<>]|.")
    cmds: list[list[object]] = []
    cur: list[object] = []
    for t in tokens:
        if set(t) <= punct:
            for piece in ops.findall(t):
                if piece[0] in "<>" or piece.startswith("&>"):
                    cur.append(REDIR)
                else:
                    if cur:
                        cmds.append(cur)
                    cur = []
        else:
            cur.append(t)
    if cur:
        cmds.append(cur)
    for cmd in cmds:
        words_all = [x for x in cmd if x is not REDIR]
        words: list[str] = []
        skip = False
        for idx, x in enumerate(cmd):
            if skip:
                skip = False
                continue
            if x is REDIR:
                skip = True
                if words and words[-1].isdigit():  # "2>file": the 2 was an fd, not a word
                    words.pop()
                continue
            words.append(x)  # type: ignore[arg-type]
        check_simple([str(x) for x in words_all], words, depth)


# --------------------------------------------------------------------------------------
# 2. Rules
# --------------------------------------------------------------------------------------

SECRET_RE = re.compile(
    r"(^|/)(\.ssh|\.hermes|\.config/bentley-backup|\.config/gh|docker/secrets)(/|$)"
    r"|(^|/)\.git-credentials$|(^|/)proc/[^/]+/environ$"
)
ENV_OK = {".env.example", ".env.sample", ".env.dist", ".env.template"}
SECRET_EXEMPT = {"ls", "test", "[", "[[", "stat", "touch", "make"}
GIT_SECRET_EXEMPT = {"check-ignore", "ls-files", "status", "rm"}
SHELLS = {"bash", "sh", "dash", "zsh", "ksh", "ash", "fish", "mksh", "csh", "tcsh"}
KEYWORDS = {"if", "then", "else", "elif", "fi", "while", "until", "do", "done", "for", "select",
            "case", "esac", "{", "}", "!", "time", "function", "coproc", "in"}


def is_secret(word: str) -> bool:
    for cand in {word, word.split("=", 1)[-1]}:
        base = cand.rstrip("/").rsplit("/", 1)[-1]
        if base == ".env" or (base.startswith(".env.") and base not in ENV_OK):
            return True
        if SECRET_RE.search(cand):
            return True
    return False


def drop_opts(w: list[str], valopts: str = "") -> list[str]:
    """Remove the leading option words after w[0]; valopts = options that take a separate value."""
    vals = set(valopts.split())
    i = 1
    while i < len(w):
        x = w[i]
        if x == "--":
            i += 1
            break
        if x.startswith("-") and x != "-":
            i += 2 if x in vals else 1
        else:
            break
    return w[i:]


def opt(x: str, full: str, minlen: int) -> bool:
    """True if x is --full, an unambiguous git-style abbreviation of it, or --full=value."""
    x = x.split("=", 1)[0]
    if not x.startswith("--"):
        return False
    return x.startswith(full) or (len(x) >= minlen and full.startswith(x))


def current_branch() -> str:
    forced = os.environ.get("GUARD_TEST_BRANCH")
    if forced is not None:
        return forced
    import subprocess

    try:
        r = subprocess.run(["git", "symbolic-ref", "--short", "-q", "HEAD"], capture_output=True,
                           text=True, timeout=3, check=False)
        return r.stdout.strip()
    except Exception:
        return ""


def check_simple(raw: list[str], w: list[str], depth: int, assigns: dict[str, str] | None = None) -> None:
    assigns = dict(assigns or {})
    while w:
        m = re.match(r"^([A-Za-z_][A-Za-z0-9_]*)\+?=(.*)$", w[0], re.S)
        if m:
            assigns[m.group(1)] = m.group(2)
            w = w[1:]
        elif w[0] in KEYWORDS:
            w = w[1:]
        else:
            break
    if not w:
        return
    name0 = w[0].rsplit("/", 1)[-1]
    sub0 = git_subcommand(w) if name0 == "git" else ""
    if not (name0 in SECRET_EXEMPT or (name0 == "git" and sub0 in GIT_SECRET_EXEMPT)):
        for x in raw:
            if is_secret(x):
                block(f"'{x}' is a secret location; do not read it through the shell "
                      "(use backend/.env.example, or ask Sebastian)")
    for _ in range(25):
        if not w:
            return
        x = w[0]
        name = x.rsplit("/", 1)[-1]
        if MARK in x and ("/" not in x or MARK in name) or ("$" in name) or ("`" in name):
            block(f"the command name '{x.replace(MARK, '$(...)')}' comes from an expansion and cannot be inspected; "
                  "write the command out literally")
        if re.search(r"[*?\[{]", name) and name not in ("[", "[["):
            block(f"the command name '{x}' contains glob/brace characters and cannot be inspected; write it out literally")
        if name in ("ssh", "scp", "sftp", "rsync", "sshfs", "sshpass", "autossh", "mosh", "ssh-copy-id"):
            block(f"'{name}' is not allowed for agents (no remote shells or copies); ask Sebastian to run it")
        if name in ("sudo", "doas", "pkexec", "su", "sudoedit"):
            block(f"'{name}' is not allowed for agents; ask Sebastian to run it")
        if name == "printenv":
            block("printenv dumps secrets from the environment; read the one value you need from backend/.env.example")
        if name == "env":
            i = 1
            while i < len(w):
                y = w[i]
                if y in ("-S", "--split-string"):
                    check_script(w[i + 1] if i + 1 < len(w) else "", depth + 1)
                    return
                if y.startswith("--split-string="):
                    check_script(y.split("=", 1)[1], depth + 1)
                    return
                if y.startswith("-S"):
                    check_script(y[2:], depth + 1)
                    return
                if y in ("-u", "-C", "--unset", "--chdir"):
                    i += 2
                elif y.startswith("-"):
                    i += 1
                elif "=" in y:
                    k, v = y.split("=", 1)
                    assigns[k] = v
                    i += 1
                else:
                    break
            w = w[i:]
            if not w:
                block("'env' without a command dumps the environment (secrets); run the command you need directly")
            continue
        if name == "export":
            if len(w) == 1 or w[1] == "-p":
                block("'export' without assignments dumps the environment (secrets)")
            return
        if name == "set":
            if len(w) == 1:
                block("bare 'set' dumps shell variables and the environment (secrets)")
            return
        if name in ("declare", "typeset"):
            if len(w) == 2 and w[1] in ("-x", "-p", "-xp", "-px"):
                block(f"'{name} {w[1]}' dumps the environment (secrets)")
            return
        if name == "command":
            if len(w) > 1 and w[1] in ("-v", "-V"):
                return
            w = drop_opts(w)
        elif name in ("builtin", "nohup", "setsid", "unbuffer", "time"):
            w = drop_opts(w)
        elif name == "exec":
            w = drop_opts(w, "-a")
        elif name == "stdbuf":
            w = drop_opts(w, "-i -o -e --input --output --error")
        elif name == "nice":
            w = drop_opts(w, "-n --adjustment")
        elif name == "ionice":
            w = drop_opts(w, "-c -n -p -P -t --class --classdata")
        elif name == "busybox":
            w = w[1:]
        elif name in ("chrt", "taskset"):
            w = drop_opts(w, "-c")[1:]
        elif name == "timeout":
            w = drop_opts(w, "-s -k --signal --kill-after")[1:]
        elif name == "flock":
            for k in range(1, len(w)):
                if w[k] in ("-c", "--command"):
                    check_script(w[k + 1] if k + 1 < len(w) else "", depth + 1)
                    return
            w = drop_opts(w, "-w -E --timeout --conflict-exit-code")[1:]
        elif name == "watch":
            check_script(" ".join(drop_opts(w, "-n --interval -w")), depth + 1)
            return
        elif name == "xargs":
            w = drop_opts(w, "-I -n -P -L -s -d -E -a -R -S -l -i -e --max-args --max-procs "
                             "--max-lines --delimiter --eof --arg-file --replace")
        elif name == "eval":
            check_script(" ".join(w[1:]), depth + 1)
            return
        elif name in SHELLS:
            check_shell(w, depth)
            return
        elif name == "find":
            for k in range(1, len(w)):
                if w[k] in ("-exec", "-execdir", "-ok", "-okdir"):
                    sub: list[str] = []
                    for y in w[k + 1:]:
                        if y in (";", "+"):
                            break
                        sub.append(y)
                    if sub:
                        check_simple(sub, sub, depth + 1, assigns)
            return
        elif name == "git":
            check_git(w)
            return
        elif name == "gh":
            check_gh(w)
            return
        elif name in ("docker", "podman", "nerdctl", "docker-compose"):
            check_docker(w, assigns)
            return
        elif name == "make":
            check_make(w, assigns)
            return
        else:
            return
    block("wrapper nesting is too deep to inspect")


def check_shell(w: list[str], depth: int) -> None:
    """bash -c "...", sh -lc "...", bash script.sh, and the stdin forms."""
    i = 1
    have_c = stdin = info = False
    while i < len(w):
        x = w[i]
        if x == "--":
            i += 1
            break
        if x in ("-o", "-O", "+o", "+O", "--rcfile", "--init-file"):
            i += 2
        elif x in ("--version", "--help", "-V"):
            info = True
            i += 1
        elif x.startswith("--"):
            i += 1
        elif x.startswith("-") and len(x) > 1:
            have_c |= "c" in x
            stdin |= "s" in x
            i += 1
        elif x.startswith("+"):
            i += 1
        else:
            break
    if have_c:
        check_script(w[i] if i < len(w) else "", depth + 1)
    elif info:
        return
    elif stdin or i >= len(w):
        block("a shell reading its commands from stdin ('| bash', 'bash <<EOF', 'bash -s') cannot be inspected; "
              "write the commands out or run a script file")


# ---- git ------------------------------------------------------------------------------

GIT_VALUE_OPTS = {"-C", "-c", "--git-dir", "--work-tree", "--namespace", "--exec-path", "--super-prefix", "--config-env"}


def git_subcommand(w: list[str]) -> str:
    i = 1
    while i < len(w):
        x = w[i]
        if x in GIT_VALUE_OPTS:
            i += 2
        elif x.startswith("-"):
            i += 1
        else:
            return x
    return ""


def check_git(w: list[str]) -> None:
    i = 1
    sub = ""
    while i < len(w):
        x = w[i]
        if x in ("-c", "--config-env"):
            val = (w[i + 1] if i + 1 < len(w) else "").lower()
            if val.startswith(("alias.", "core.hookspath")):
                block(f"git {x} {val} can smuggle a forbidden git command or skip hooks; remove the override")
            i += 2
        elif x in GIT_VALUE_OPTS:
            i += 2
        elif x.startswith("-"):
            i += 1
        else:
            sub = x
            i += 1
            break
    a = w[i:]
    if sub == "push":
        git_push(a)
    elif sub == "commit":
        git_commit(a)
    elif sub == "tag":
        git_tag(a)
    elif sub in ("update-ref", "symbolic-ref"):
        for x in a:
            if re.match(r"^refs/(tags/|heads/(main|master)$|remotes/[^/]+/(main|master)$)", x):
                block(f"git {sub} on '{x}' would move a tag or main behind the guards; use a normal commit and a PR")
    elif sub == "config":
        reading = any(x in ("--get", "--get-all", "--get-regexp", "--list", "-l") for x in a)
        for x in a:
            if x.lower().startswith(("alias.", "core.hookspath")) and not reading:
                block(f"setting '{x}' in git config can disable hooks or smuggle forbidden git commands")


def git_push(a: list[str]) -> None:
    pos: list[str] = []
    has_repo = False  # with --repo the remote is named by the option, so every positional is a refspec
    k = 0
    while k < len(a):
        x = a[k]
        if x == "--":
            pos.extend(a[k + 1:])
            break
        if x in ("-o", "--push-option", "--receive-pack", "--exec", "--repo"):
            has_repo |= x == "--repo"
            k += 2
            continue
        if x.startswith("--repo="):
            has_repo = True
        if opt(x, "--no-verify", 6):
            block("git push --no-verify skips the pre-push hook; fix what the hook reports instead")
        if opt(x, "--force", 5):
            block("force-pushing is not allowed; push a new commit or ask Sebastian")
        if opt(x, "--delete", 5):
            block("deleting remote refs is not allowed; ask Sebastian")
        if opt(x, "--mirror", 5):
            block("git push --mirror overwrites the remote; ask Sebastian")
        if opt(x, "--prune", 5):
            block("git push --prune deletes remote refs; ask Sebastian")
        if opt(x, "--all", 4):
            block("git push --all would include main; push the one branch you mean")
        if opt(x, "--tags", 5) or opt(x, "--follow-tags", 5):
            block("pushing tags is not allowed; tags are created by the release workflow")
        if x.startswith("--"):
            pass
        elif re.fullmatch(r"-[a-zA-Z]+", x):
            if "f" in x:
                block("force-pushing (-f) is not allowed; push a new commit or ask Sebastian")
            if "d" in x:
                block("deleting remote refs (-d) is not allowed; ask Sebastian")
        elif x.startswith("-"):
            pass
        else:
            pos.append(x)
        k += 1
    refspecs = pos if has_repo else pos[1:]
    for r in refspecs:
        if r == "tag":
            block("pushing tags is not allowed; tags are created by the release workflow")
        if r.startswith("+"):
            block("force-pushing (+refspec) is not allowed; push a new commit or ask Sebastian")
        if "*" in r:
            block("wildcard refspecs can include main; name the branch you mean")
        if r.startswith(":"):
            block("deleting a remote branch (:ref) is not allowed; ask Sebastian")
        src, _, dst = r.partition(":")
        dst = dst or src
        if src.startswith("refs/tags/") or dst.startswith("refs/tags/"):
            block("pushing tags is not allowed; tags are created by the release workflow")
        dst = dst.removeprefix("refs/heads/")
        if dst == "HEAD":
            dst = current_branch()
        if dst in ("main", "master"):
            block(f"pushing to {dst} is not allowed; push a feature branch and open a PR")
    if not refspecs and current_branch() in ("main", "master"):
        block("you are on main; 'git push' would update it. Switch to a feature branch (git switch -c ...) and push that")


def git_commit(a: list[str]) -> None:
    value_opts = {"-m", "-F", "-C", "-c", "-t", "--message", "--file", "--author", "--date", "--reuse-message",
                  "--reedit-message", "--template", "--cleanup", "--fixup", "--squash", "--trailer"}
    k = 0
    while k < len(a):
        x = a[k]
        if x in value_opts:
            k += 2
            continue
        if opt(x, "--no-verify", 6):
            block("git commit --no-verify skips the pre-commit hook; fix what the hook reports instead")
        if re.match(r"^-[a-zA-Z]", x) and not x.startswith("--"):
            for ch in x[1:]:
                if ch == "n":
                    block("git commit -n is --no-verify and skips the pre-commit hook; fix what the hook reports instead")
                if ch in "mFCctSu":
                    break
        k += 1


def git_tag(a: list[str]) -> None:
    msg = "creating, changing or deleting tags is not allowed (tags come from the release workflow); listing tags is fine"
    have_list = have_pos = False
    k = 0
    while k < len(a):
        x = a[k]
        if x in ("--contains", "--no-contains", "--merged", "--no-merged", "--points-at"):
            have_list = True
            k += 2
            continue
        if x in ("-l", "--list") or x.startswith(("--sort", "--format", "--color")) or x in (
                "--column", "--no-column", "--omit-empty", "-i", "--ignore-case", "-v", "--verify") or re.fullmatch(r"-n\d*", x):
            have_list = True
        elif x.startswith("--"):
            if any(opt(x, f, 4) for f in ("--annotate", "--sign", "--local-user", "--delete", "--force", "--message",
                                          "--file", "--edit", "--cleanup")):
                block(msg)
        elif x.startswith("-") and len(x) > 1:
            for ch in x[1:]:
                if ch in "asudfmFe":
                    block(msg)
                if ch == "l":
                    have_list = True
        else:
            have_pos = True
        k += 1
    if have_pos and not have_list:
        block("creating tags is not allowed (tags come from the release workflow); listing tags is fine: git tag -l / git describe --tags")


# ---- gh -------------------------------------------------------------------------------

GH_API_BLOCKED = re.compile(
    r"rulesets|protection|actions/secrets|actions/variables|(^|/)hooks|releases|git/refs|git/tags|"
    r"/merge($|/)|/merges|labels|rerun|dispatches|collaborators|/keys|environments"
)


def check_gh(w: list[str]) -> None:
    i = 1
    groups: list[str] = []
    while i < len(w) and len(groups) < 2:
        x = w[i]
        if x in ("-R", "--repo", "--hostname"):
            i += 2
        elif x.startswith("-"):
            i += 1
        else:
            groups.append(x)
            i += 1
    g1 = groups[0] if groups else ""
    g2 = groups[1] if len(groups) > 1 else ""
    a = w[1:]
    for k, x in enumerate(a):
        v = ""
        if x in ("--add-label", "--label", "-l"):
            v = a[k + 1] if k + 1 < len(a) else ""
        elif x.startswith(("--add-label=", "--label=")):
            v = x.split("=", 1)[1]
        elif x.startswith("-l") and not x.startswith("--") and len(x) > 2:
            v = x[2:]
        if "release:" in v.lower() or "release%3a" in v.lower():
            block("the release label decides the version bump on merge and is set by Sebastian only; leave it off")
    if g1 == "release":
        block("gh release is not allowed; releases are cut by the release-tag workflow")
    if g1 == "repo":
        block("gh repo is not allowed (it can change repository settings); ask Sebastian")
    if g1 == "secret":
        block("gh secret is not allowed; ask Sebastian")
    if g1 == "pr" and g2 == "merge":
        block("gh pr merge is not allowed; Sebastian merges")
    if g1 == "run" and g2 == "rerun":
        block("gh run rerun is not allowed; push a commit if a re-run is needed")
    if g1 == "auth" and any(x in ("token", "--show-token", "-t") for x in a):
        block("printing the gh token is not allowed")
    if g1 == "alias" and g2 in ("set", "import"):
        block("gh aliases could hide forbidden commands; do not set them")
    if g1 in ("codespace", "cs") and g2 in ("ssh", "cp"):
        block(f"gh codespace {g2} is a remote shell/copy; ask Sebastian")
    if g1 == "api":
        check_gh_api(a[1:])


def check_gh_api(a: list[str]) -> None:
    method = ""
    has_fields = False
    fields = ""
    endpoint = ""
    k = 0
    while k < len(a):
        x = a[k]
        if x in ("-X", "--method"):
            method = a[k + 1] if k + 1 < len(a) else ""
            k += 1
        elif x.startswith("-X") and len(x) > 2:
            method = x[2:]
        elif x.startswith("--method="):
            method = x.split("=", 1)[1]
        elif x in ("-f", "-F", "--field", "--raw-field"):
            has_fields = True
            fields += " " + (a[k + 1] if k + 1 < len(a) else "")
            k += 1
        elif re.match(r"^(-[fF].+|--field=|--raw-field=)", x):
            has_fields = True
            fields += " " + x
        elif x == "--input":
            has_fields = True
            k += 1
        elif x.startswith("--input="):
            has_fields = True
        elif x in ("-H", "--header", "-q", "--jq", "-t", "--template", "--hostname", "--cache", "-p", "--preview"):
            k += 1
        elif x.startswith("-"):
            pass
        elif not endpoint:
            endpoint = x
        k += 1
    method = method.upper()
    is_write = method in ("POST", "PUT", "PATCH", "DELETE") or (method == "" and has_fields)
    if not is_write:
        return
    ep = endpoint.lower()
    if ep == "graphql" and "mutation" in fields.lower():
        block("gh api graphql mutations are not allowed")
    if GH_API_BLOCKED.search(ep):
        block(f"gh api write ({method or 'POST'}) against '{endpoint}' is not allowed (rulesets, branch protection, "
              "secrets, hooks, releases, refs, merges, labels are Sebastian's); reads (-X GET) are fine")


# ---- docker / compose / make ----------------------------------------------------------


def default_project() -> str:
    root = os.environ.get("CLAUDE_PROJECT_DIR") or os.getcwd()
    try:
        with open(os.path.join(root, "compose.yaml"), encoding="utf-8") as fh:
            m = re.search(r"^name:\s*(\S+)", fh.read(), re.M)
            if m:
                return m.group(1).strip("'\"")
    except OSError:
        pass
    return "bentley"


def project_is_default(project: str | None, assigns: dict[str, str]) -> bool:
    eff = project or assigns.get("COMPOSE_PROJECT_NAME") or os.environ.get("COMPOSE_PROJECT_NAME") or ""
    return eff in ("", default_project())


def check_docker(w: list[str], assigns: dict[str, str]) -> None:
    words = w[1:]
    if "prune" in words:
        idx = words.index("prune")
        if any(x in ("system", "volume", "image", "container", "builder", "buildx", "network") for x in words[:idx]):
            block("docker ... prune destroys state (volumes, images, databases); ask Sebastian")
    if "printenv" in words or (len(words) > 1 and words[-1] == "env"):
        block("dumping a container's environment prints secrets")
    for k, x in enumerate(words[:-1]):
        if x == "volume" and words[k + 1] in ("rm", "remove"):
            if any(y.startswith("frische_") for y in words[k + 2:]):
                block("docker volume rm on a frische_* volume destroys the default dev stack's data; ask Sebastian")
    compose: list[str] | None = None
    if w[0].rsplit("/", 1)[-1] == "docker-compose":
        compose = words
    elif "compose" in words:
        compose = words[words.index("compose") + 1:]
    if compose is not None:
        check_compose(compose, assigns)


def check_compose(args: list[str], assigns: dict[str, str]) -> None:
    project: str | None = None
    value_opts = {"-f", "--file", "--profile", "--env-file", "--project-directory", "--ansi", "--parallel",
                  "--progress", "-c", "--context"}
    i = 0
    sub = ""
    while i < len(args):
        x = args[i]
        if x in ("-p", "--project-name"):
            project = args[i + 1] if i + 1 < len(args) else ""
            i += 2
        elif x.startswith("--project-name="):
            project = x.split("=", 1)[1]
            i += 1
        elif x.startswith("-p") and not x.startswith("--") and len(x) > 2:
            project = x[2:].lstrip("=")
            i += 1
        elif x in value_opts:
            i += 2
        elif x.startswith("-"):
            i += 1
        else:
            sub = x
            i += 1
            break
    rest = args[i:]
    if sub == "down" and any(x in ("--volumes",) or opt(x, "--volumes", 5) or re.fullmatch(r"-[a-zA-Z]*v[a-zA-Z]*", x)
                             for x in rest):
        if project_is_default(project, assigns):
            block("'docker compose down -v' on the default project 'bentley' destroys the dev database; "
                  "use your own project name (docker compose -p bentley-<name> down -v) or ask Sebastian")


def check_make(w: list[str], assigns: dict[str, str]) -> None:
    args = w[1:]
    targets = [x for x in args if not x.startswith("-") and "=" not in x]
    if not any(t in ("down", "restart") for t in targets):
        return
    mk = {x.split("=", 1)[0]: x.split("=", 1)[1] for x in args if "=" in x and not x.startswith("-")}
    project = mk.get("COMPOSE_PROJECT_NAME") or assigns.get("COMPOSE_PROJECT_NAME")
    m = re.search(r"(?:\s-p[\s=]*|--project-name[\s=]+)(\S+)", " " + mk.get("COMPOSE", ""))
    if m:
        project = m.group(1)
    if project_is_default(project, assigns):
        block("'make down' / 'make restart' run 'docker compose down --volumes' on the default project 'bentley' and destroy "
              "the dev database; use COMPOSE_PROJECT_NAME=bentley-<name> or ask Sebastian")


# --------------------------------------------------------------------------------------


def main() -> int:
    try:
        data = json.loads(sys.stdin.read())
        if not isinstance(data, dict):
            raise ValueError("not an object")
    except Exception as exc:
        print(f"guard-bash: hook input is not valid JSON ({exc}); failing closed.", file=sys.stderr)
        return 2
    if data.get("tool_name") not in ("Bash", "Monitor", None, ""):
        return 0
    tool_input = data.get("tool_input") or {}
    command = tool_input.get("command") if isinstance(tool_input, dict) else None
    if not isinstance(command, str) or not command.strip():
        return 0
    try:
        check_script(command)
    except Block as exc:
        print(f"guard-bash: BLOCKED - {exc} (a human can run this in their own shell; "
              "do not work around the block, report it)", file=sys.stderr)
        return 2
    except Exception as exc:  # fail closed on a bug in the guard itself
        print(f"guard-bash: internal error ({type(exc).__name__}: {exc}); failing closed.", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
