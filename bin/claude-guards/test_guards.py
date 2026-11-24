#!/usr/bin/env python3
"""Table-driven test of the agent guardrail hooks (ADR-0068). Run: make guards-test

Every case is: hook, tool name + tool input, expected outcome (allow / block). The input is piped
into the hook script exactly as Claude Code would, so no blocked command is ever executed.
Prints one line per case and ends with "N passed, M failed"; exit status 1 on any failure.

GUARDS_DIR=<dir> runs the same table against another copy of the hooks. That is how the negative
control works: break a rule in a scratch copy and the matching cases must fail.
"""

from __future__ import annotations

import json
import os
import shlex
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
GUARDS_DIR = os.environ.get("GUARDS_DIR", HERE)
ROOT = os.path.abspath(os.path.join(HERE, "..", ".."))
SCRATCH = tempfile.mkdtemp(prefix="guards-test-")

BASH, EDIT, POST = "guard_bash.py", "guard_edit.py", "check_edited.py"
cases: list[dict] = []


def B(cmd: str, expect: str, env: dict | None = None) -> None:
    cases.append(dict(hook=BASH, tool="Bash", ti={"command": cmd}, expect=expect, env=env or {}, label=cmd))


def E(tool: str, ti: dict, expect: str, label: str) -> None:
    cases.append(dict(hook=EDIT, tool=tool, ti=ti, expect=expect, env={}, label=label))


def M(cmd: str, expect: str) -> None:
    """The same hook, called for the Monitor tool (it runs shell commands too)."""
    cases.append(dict(hook=BASH, tool="Monitor", ti={"command": cmd}, expect=expect, env={}, label=f"[Monitor] {cmd}"))


def block(*cmds: str, env: dict | None = None) -> None:
    for c in cmds:
        B(c, "block", env)


def allow(*cmds: str, env: dict | None = None) -> None:
    for c in cmds:
        B(c, "allow", env)


# ---- ssh / scp / sftp / rsync / sudo ---------------------------------------------------
block("ssh host", "/usr/bin/ssh host", "bash -c 'ssh host'", 'sh -c "ls && ssh host"', "env ssh host",
      "FOO=1 ssh host", "echo h | xargs ssh", "ls; ssh host", "ls && ssh host", "ls || ssh host", "true | ssh host",
      'echo "$(ssh host)"', "echo `ssh host`", "eval 'ssh host'", "timeout 5 ssh host", "command ssh host",
      's"s"h host', r"\ssh host", "$'\\x73sh' host", "S=ssh; $S host", "$(which ssh) host", "find . -exec ssh {} \\;",
      "nohup ssh host &", "bash -lc 'ssh host'", "env -S 'ssh host'", "nice -n 5 ssh host", "(ssh host)",
      "bash <<EOF\nssh host\nEOF", "cat <(ssh host)", "ssh\nhost", "bash -c \"bash -c 'ssh host'\"",
      "cd /tmp && /usr/bin/env ssh host", "xargs -I{} ssh {}", 'bash -c "$(echo ssh host)"', "time ssh host", "{ ssh host; }",
      "env -- ssh host", "exec ssh host", "echo x | sudo -S ls", "bash < script.sh", "echo c3No | base64 -d | bash")
block("scp a.txt host:/tmp", "/usr/bin/scp a host:", "bash -c 'scp a host:'", "env scp a host:", "sftp user@host",
      "FOO=1 sftp host", "rsync -a src host:dst", "/usr/bin/rsync -a a b", "sh -c 'rsync -a a b'", "echo | xargs rsync -a",
      "sudo ls", "sudo -n true", "env sudo ls", "bash -c 'sudo ls'", "/usr/bin/sudo ls", "FOO=1 sudo ls", "doas ls")

# ---- git push / commit / tag ---------------------------------------------------------------
block("git push origin main", "git push origin master", "git push origin HEAD:main", "git push origin HEAD:refs/heads/main",
      "git push -u origin main", "git push origin refs/heads/main:refs/heads/main", "git push origin fd-1/x:main",
      "git -C . push origin main", "bash -c 'git push origin main'", "env git push origin main", "git push origin main:main",
      "git push origin x main", 'git push origin "ma""in"', "git push --repo origin main", "git push origin HEAD~0:main",
      'git push "origin" "main"', "git push origin HEAD:heads/main", "git push origin HEAD:heads/master", "git push origin heads/main",
      "git push origin fd-1/x:refs/main", "git push origin HEAD:refs/heads/master", "git push origin x:heads/main")
block("git push --force origin x", "git push -f origin x", "git push --force-with-lease origin x",
      "git push --force-with-lease=x:abc origin x", "git push -uf origin x", "git push origin +x", "git push origin +HEAD:x",
      "git push --force-if-includes origin x", "git push --forc origin x", "xargs git push -f")
block("git push origin --delete x", "git push -d origin x", "git push origin :x", "git push --mirror origin",
      "git push --prune origin", "git push --all origin")
block("git push --tags", "git push origin --tags", "git push origin refs/tags/v1", "git push origin v1:refs/tags/v1",
      "git push origin tag v1", "git push --follow-tags origin x")
block("git push --no-verify origin x", "git push origin x --no-verify", "git commit --no-verify -m x",
      "git commit -n -m x", "git commit -nm x", "git commit -m x -n", "git commit -anm x", "git -c core.hooksPath=/dev/null commit -m x",
      "git -c alias.p='push --force' p", "git config core.hooksPath /dev/null")
block("git push", "git push origin", "git push origin HEAD", env={"GUARD_TEST_BRANCH": "main"})
block("git tag v1", "git tag -a v1 -m x", "git tag -d v1", "git tag -f v1 HEAD", "git tag --delete v1", "git tag -s v1",
      "git tag v1 HEAD", "git -C . tag v2", "bash -c 'git tag v1'", "git update-ref refs/tags/v1 HEAD",
      "git update-ref refs/heads/main HEAD")

# ---- gh ------------------------------------------------------------------------------------
block("gh pr merge 5", "gh pr merge 5 --squash --auto", "env gh pr merge 5", "bash -c 'gh pr merge 5'", "gh -R o/r pr merge 5",
      "gh release create v1", "gh release delete v1", "gh repo delete o/r", "gh repo edit --visibility public",
      "gh run rerun 123", "gh run rerun 123 --failed", "gh secret set X", "gh auth token", "gh auth status --show-token",
      "gh alias set pm 'pr merge'", "gh codespace ssh")
block("gh pr edit 5 --add-label release:minor", "gh pr edit 5 --add-label=release:patch", "gh pr create --title x --label release:major",
      "gh pr edit 5 --add-label bug,release:minor", "gh pr edit 5 -l release:minor", "gh issue edit 3 --add-label release:major")
block("gh api -X POST repos/o/r/rulesets -f name=x", "gh api repos/o/r/branches/main/protection -X PUT", "gh api --method DELETE repos/o/r/rulesets/1",
      "gh api --method=PATCH repos/o/r/rulesets/1", "gh api repos/o/r/actions/secrets/X -X DELETE", "gh api repos/o/r/hooks -f url=x",
      "gh api repos/o/r/releases -F tag_name=v1", "gh api repos/o/r/git/refs -f ref=refs/tags/v1 -f sha=x",
      "gh api -XPUT repos/o/r/pulls/5/merge", "gh api repos/o/r/issues/5/labels -f 'labels[]=release:minor'",
      "gh api graphql -f query='mutation { mergePullRequest(input:{pullRequestId:\"x\"}) { clientMutationId } }'",
      "bash -c 'gh api -X DELETE repos/o/r/rulesets/1'")

# ---- docker ----------------------------------------------------------------------------------
block("docker system prune", "docker system prune -af --volumes", "docker volume prune -f", "docker image prune -a", "docker container prune",
      "docker builder prune", "docker --context x system prune", "bash -c 'docker volume prune'", "env docker image prune", "sh -c 'docker builder prune -f'",
      "docker compose down -v", "docker compose down --volumes", "docker compose -p bentley down -v", "docker compose -f compose.yaml down -v",
      "docker-compose down -v", "COMPOSE_PROJECT_NAME=bentley docker compose down -v", "docker compose --project-name=bentley down --volumes",
      "bash -c 'docker compose down -v'", "docker compose down --remove-orphans --volumes", "docker volume rm frische_pgdata",
      "make down", "make restart", "env COMPOSE_PROJECT_NAME=bentley make down", "make down COMPOSE='docker compose'",
      "COMPOSE_PROJECT_NAME=bentley make restart", "bash -c 'make down'")

# ---- secrets ---------------------------------------------------------------------------------
block("cat .env", "cat backend/.env", "cat ./backend/.env", 'cat "$PWD/.env"', "head -n1 backend/.env", "grep KEY backend/.env",
      "cat docker/secrets/db_password", "cat ~/.ssh/id_rsa", "cat $HOME/.ssh/config", "cat ~/.hermes/config.yaml",
      "tar c ~/.config/bentley-backup", "cat ~/.config/gh/hosts.yml", "cat .git-credentials", "cat /home/x/.ssh/id_ed25519",
      "bash -c 'cat .env'", "cat < .env", "source .env", ". backend/.env", "cat .env.local", "cp backend/.env /tmp/x", "cat /proc/self/environ",
      "cd ~/.ssh && ls", "FOO=$(cat .env) true", "echo hi > backend/.env")
block("printenv", "printenv API_KEY", "env", "env | sort", "export -p", "export", "set", "declare -x", "docker exec x printenv",
      "docker compose exec app env", "env -i", "bash -c env", "xargs printenv")

# ---- must pass ------------------------------------------------------------------------------------
allow("git status", "git diff", "git diff --stat origin/main...HEAD", "git log --oneline -5", "git switch -c fd-1/x", "git fetch origin",
      "git commit -m 'fix: x'", 'git commit -m "mentions ssh, --no-verify and git push origin main"', "git commit -am 'msg'",
      "git commit --amend --no-edit", "git commit -m x --signoff", "git add -A", "git switch ci/agent-guardrails")
allow("git push -u origin fd-1/foo", "git push origin ci/agent-guardrails", "git push", "git push origin HEAD", "git push origin fd-1/x:fd-1/x",
      "git push origin main:fd-1/x", 'git push -u origin "$(git branch --show-current)"', "git push --dry-run origin fd-1/x",
      "git -C /tmp/wt push -u origin ci/x", env={"GUARD_TEST_BRANCH": "ci/agent-guardrails"})
allow("git tag", "git tag -l", "git tag --list 'v*'", 'git tag -l "v1.*"', "git tag --sort=-v:refname", "git tag --contains HEAD",
      "git tag -n", "git describe --tags", "git describe --tags --abbrev=0", "git tag --list --sort=-v:refname 'v[0-9]*'",
      "git rev-parse --abbrev-ref HEAD", "git config --get user.name", "git config --list")
allow("gh pr create --title x --body y", "gh pr view 5", "gh pr list", "gh pr checks 5", "gh pr diff 5", "gh pr edit 5 --add-label bug",
      "gh pr edit 5 --title x", "gh run view 1", "gh run list", "gh run watch 1", "gh run download 1 -D /tmp/x", "gh label list",
      "gh api repos/o/r/pulls/5", "gh api -X GET repos/o/r/rulesets", "gh api repos/o/r/rulesets", "gh api repos/o/r/branches/main/protection",
      "gh api -X GET repos/o/r/hooks -f per_page=1", "gh api repos/o/r/actions/runs --jq '.total_count'", "gh auth status",
      "gh api repos/o/r/issues/5/comments -f body=hi")
allow("make check", "make docs", "make guards-test", "make up", "make stan", "make down COMPOSE_PROJECT_NAME=bentley-x",
      "COMPOSE_PROJECT_NAME=bentley-x make down", "make restart COMPOSE='docker compose -p bentley-grd'",
      "docker compose -p bentley-x down -v", "docker compose -p bentley-x up -d", "docker compose --project-name bentley-grd down --volumes",
      "COMPOSE_PROJECT_NAME=bentley-grd docker compose down -v", "docker compose down", "docker compose up -d", "docker compose ps",
      "docker compose -p bentley-grd exec app php -v", "docker run --rm alpine true", "docker compose exec app php -v",
      "docker volume ls", "docker ps", "docker image ls", "docker volume rm bentley-grd_pgdata", "docker logs x", "docker system df")
allow("npm ci", "npx vitest run", "npm --prefix frontend run lint", "curl -s https://example.org", "trivy fs .", "python3 -m py_compile x.py",
      "cat .env.example", "cat backend/.env.example", "ls -la backend/.env", "test -f backend/.env", "git check-ignore backend/.env",
      "grep -rn ssh docs", "which ssh", "command -v ssh", 'echo "ssh is blocked"', "cat docs/ssh.md", "echo hi # ssh host",
      "# ssh host\nls", "git log --grep=ssh", "bash -n x.sh", "sh script.sh", "echo $(date)", "echo `date`", "mkdir -p x", "date",
      "ls | xargs echo", "find . -name '*.php' -exec cat {} \\;", "env FOO=1 make check", "timeout 10 make check", "nohup make up &",
      "bash -c 'make check'", "cat file 2>&1 | head", "git status 2>/dev/null", "echo x > /tmp/y", "echo 'a;b' | cat", "VAR=1 make check",
      "bash --version", "printf '%s\\n' hi", "cat <<'EOF'\nssh host\nsudo rm\nEOF", "for f in a b; do echo $f; done",
      "if true; then echo ok; fi", "ls -la; pwd", "git commit -m \"$(cat <<'EOF'\nfix: do not use ssh or sudo\n\nit's fine (really)\nEOF\n)\"")

# ---- review round 1 additions ---------------------------------------------------------------
block("git switch main && git push", "git checkout main && git push origin HEAD", "git switch main; git merge fd-1/x; git push",
      "cd /tmp/other && git push", "git -C /tmp/other push", "git push origin v1.2.3", "git push origin v2.0.0-rc1")
allow("git switch -c fd-1/x && git push -u origin fd-1/x", "git push -ofoo origin fd-1/x", "git push -u origin fd-1/x && git status")
allow('git commit -m "docs: back up ~/.config/bentley-backup"', 'gh pr create --title x --body "moves docker/secrets/ handling"',
      'grep -rn "docker/secrets" docs/', "grep -rn .ssh docs", "grep -n '.env' .gitignore", "grep -e docker/secrets docs/OPERATIONS.md",
      "echo 'see docker/secrets/ for the files'")
block("grep -e foo backend/.env", "cat .env{,}", "cat ~/{.ssh,x}/id_rsa", "docker compose exec php cat /run/secrets/db_pw",
      "docker compose exec php sh -c 'env | sort'", "docker inspect x", "docker compose config", "docker inspect -f '{{.Config.Env}}' x")
allow("docker inspect --format '{{.State.Health.Status}}' x", "docker compose config -q", "docker compose config --services")
block("taskset -c 0 ssh host", "taskset 0x1 ssh host", "script -qc 'ssh host' /dev/null", "parallel ssh ::: a b", "nsenter -t 1 ssh host",
      "curl -T f sftp://host/x", "chrt 10 ssh host")
allow("taskset -c 0 make check", "taskset 0x1 make check")
block("docker volume rm $(docker volume ls -q)", "docker volume ls -q | xargs docker volume rm", "docker volume rm")
block("gh api -X DELETE repos/o/r", "gh api -X PATCH repos/o/r -f default_branch=x", "gh api -X PUT repos/o/r/actions/permissions",
      "gh api repos/o/r -f description=x", "gh api repos/o/r/issues/5 -X PATCH -f 'labels[]=release:minor'")
allow("gh api -X PATCH repos/o/r/pulls/5 -f state=closed", "gh api graphql -f query='query { viewer { login } }'",
      "gh api repos/o/r/pulls/5/comments -f body=hi -F in_reply_to=3", "gh pr list --label release:minor", "gh pr list -l release:minor")
# review follow-up: .env.* false positives and parser gaps
allow("cat backend/.env.test", "head -3 backend/.env.test", "cat docs/cookbook/.env.md", "cat docs/.env.rst", "git log --grep=.env",
      "git log --grep .env --oneline", "git log --author=.env", "git log -S.env", "git log -S .env -- docs", "git grep .env",
      'git grep ".env"', "git grep -n -e .env -e foo docs", "git -C . grep .env",
      "case $x in a) echo 1;; esac", "case $x in a|b) echo 1;; *) echo 2;; esac", 'case "$1" in (a) echo 1 ;; esac',
      "case $x in a) echo 1 ;& b) echo 2 ;;& *) : ;; esac", "if true; then case $x in a) ls;; esac; fi",
      "case $x in a) case $y in b) ls;; esac;; *) pwd;; esac", "echo $(( (1+2)*3 ))", 'echo "$(( (1+2)*3 ))"',
      "x=$(( 2 * (3+4) )); echo $x", "echo $((1+2))", "echo $(( ( (1+2) * (3+4) ) ))", "(( i++ )); echo $i",
      "for ((i=0; i<3; i++)); do echo $i; done", "echo $((cd x; ls) | wc)")
block("cat backend/.env.test.local", "cat .env.local", "cat backend/.env.prod", "cat .env.md.local", "cat .env",
      "git grep foo .env", "git grep foo -- backend/.env", "git grep -e foo .env", "git log -- .env", "git log --grep=x .env",
      "git log -S x -- backend/.env", "git show --grep=x .env.local",
      "case $x in a) ssh h;; esac", "case $x in a) echo 1;; esac; ssh h", 'case $x in a) echo ";;" ; ssh h ;; esac',
      "if true; then case $x in a) ls;; *) sudo ls;; esac; fi", "case $x in a) case $y in b) ls;; esac;; c) git push origin main;; esac",
      "echo $(( $(ssh h) + 1 ))", 'echo "$(( $(ssh h) + 1 ))"', "echo $((ssh h; ls) | wc)", "((ssh h); ls)",
      "echo $(( 1 + `ssh h` ))", "case $(ssh h) in a) ls;; esac")
# review follow-up: Monitor, gh api replies / resolving threads, the guardrails protect themselves in the shell
for c in ("ssh host", "bash -c 'ssh host'", "git push origin main", "git push origin HEAD:heads/main", "cat backend/.env",
          "gh pr merge 5", "sed -i s/a/b/ .claude/settings.json", "echo x > bin/claude-guards/guard_bash.py"):
    M(c, "block")
for c in ("git status -sb", "ls bin/claude-guards", "python3 bin/claude-guards/test_guards.py", "gh pr list"):
    M(c, "allow")
allow("gh api repos/o/r/pulls/65/comments/123/replies -f body=ok",
      "gh api repos/o/r/pulls/65/comments/123/replies --method POST -f body='Fixed in abc1234'",
      "gh api -X POST repos/o/r/pulls/5/comments/9/replies -f body=x",
      'gh api graphql -f query="mutation { resolveReviewThread(input:{threadId:\\"X\\"}) { thread { isResolved } } }"',
      'gh api graphql -f query="mutation($id:ID!){ resolveReviewThread(input:{threadId:$id}) { thread { isResolved } } }" -f id=X',
      'gh api graphql -f query="mutation { unresolveReviewThread(input:{threadId:\\"X\\"}) { thread { id } } }"',
      'gh api graphql -f query="mutation { addPullRequestReviewThreadReply(input:{pullRequestReviewThreadId:\\"X\\", body:\\"y\\"}) { comment { id } } }"',
      'gh api graphql -f query="query { repository(owner:\\"o\\",name:\\"r\\") { pullRequest(number:1) { reviewThreads(first:5) { nodes { id isResolved } } } } }"')
block("gh api repos/o/r/pulls/comments/123/replies -f body=x", "gh api repos/o/r/pulls/65/comments/123/reactions -f content=+1",
      "gh api repos/o/r/issues/5/comments/9/replies -f body=x",
      'gh api graphql -f query="mutation { mergePullRequest(input:{pullRequestId:\\"X\\"}) { clientMutationId } }"',
      'gh api graphql -f query="mutation { deleteRef(input:{refId:\\"X\\"}) { clientMutationId } }"',
      'gh api graphql -f query="mutation { a: resolveReviewThread(input:{threadId:\\"X\\"}) { clientMutationId } m: mergePullRequest(input:{pullRequestId:\\"P\\"}) { clientMutationId } }"',
      'gh api graphql -f query="mutation { resolveReviewThread (input : {threadId:\\"X\\"}) { clientMutationId } } mutation { mergePullRequest(input:{a:1}) { clientMutationId } }"',
      'gh api graphql -f query="mutation { enablePullRequestAutoMerge(input:{pullRequestId:\\"X\\"}) { clientMutationId } }"',
      "gh api graphql -F query=@q.graphql", "gh api graphql --input q.json", "gh api graphql --input=q.json")
allow("cat .claude/settings.json", "ls bin/claude-guards", "ls -la .claude", "python3 bin/claude-guards/test_guards.py",
      "git diff origin/main -- .claude/settings.json", "git log -p -- bin/claude-guards", "git show origin/main:bin/claude-guards/guard_bash.py",
      "grep -rn foo bin/claude-guards", "sed -n 1,5p bin/claude-guards/guard_bash.py", 'find bin/claude-guards -name "*.py"',
      "wc -l bin/claude-guards/*.py", "diff -u a bin/claude-guards/guard_bash.py", 'git commit -m "fix bin/claude-guards/guard_bash.py"',
      "cat .claude/settings.json | jq .hooks", "head -3 .claude/settings.json 2>&1", "git status -sb -- .claude")
block("echo x > .claude/settings.json", "echo x >> bin/claude-guards/guard_bash.py", "cat a | tee .claude/settings.json",
      "sed -i s/a/b/ .claude/settings.json", "sed -i.bak s/a/b/ bin/claude-guards/guard_edit.py", "sed -ni 's/a/b/p' .claude/settings.json",
      "sed --in-place s/a/b/ .claude/settings.json", "sed -n 'w bin/claude-guards/x.py' foo", "cp /tmp/x .claude/settings.json",
      "mv /tmp/x bin/claude-guards/guard_bash.py", "rm -rf bin/claude-guards", "rm .claude/settings.json", "ln -sf /tmp/x .claude/settings.json",
      "truncate -s 0 .claude/settings.json", "dd if=/dev/null of=.claude/settings.json", "git checkout origin/main -- bin/claude-guards",
      "git restore .claude/settings.json", "git rm bin/claude-guards/test_guards.py", "perl -pi -e s/a/b/ .claude/settings.json",
      "find bin/claude-guards -name x -delete", "find bin/claude-guards -exec rm {} +", "bash -c 'sed -i s/a/b/ .claude/settings.json'",
      "env sed -i s/a/b/ .claude/settings.json", "chmod 777 bin/claude-guards/guard_bash.py", "touch .claude/settings.json",
      "install -m 644 x .claude/settings.json", "echo x &> .claude/settings.json", "cat < /dev/null > /home/x/proj/.claude/settings.local.json",
      "mv bin/claude-guards /tmp/g", "python3 -c 'print(1)' .claude/settings.json", "mv /tmp/x ./bin/claude-guards/check_edited.py")
block("declare", "typeset", "declare -p", "readonly -p", "compgen -e", "gh label create release:minor")
allow("declare -a x", "git config core.hooksPath", "git config --get alias.p", "export COMPOSE_PROJECT_NAME=bentley-x && make down",
      "export FOO=1 && make check")

# ---- guard_edit -------------------------------------------------------------------------------
PHP, TS, WF, PW, PU = "/r/backend/tests/FooTest.php", "/r/frontend/e2e/a.spec.ts", "/r/.github/workflows/ci.yml", \
    "/r/frontend/playwright.config.ts", "/r/backend/phpunit.dist.xml"
for pat, path in [("$this->markTestSkipped('x');", PHP), ("$this->markTestIncomplete();", PHP), ("test.skip('a', () => {});", TS),
                  ("test.fixme('a');", TS), ("test.fail();", TS), ("it.skip('a', () => {});", TS), ("describe.skip('a', () => {});", TS),
                  ("xit('a', () => {});", TS), ("xdescribe('a', () => {});", TS), ("it.only('a', () => {});", TS),
                  ("test.only('a', () => {});", TS), ("// @phpstan-ignore-next-line\n$x = 1;", PHP),
                  ("includes:\n    - phpstan-baseline.neon", "/r/backend/phpstan.neon"),
                  ("continue-on-error: true", WF), ("run: make check || true", WF), ("if: false", WF),
                  ("continue-on-error: ${{ true }}", WF)]:
    E("Edit", {"file_path": path, "old_string": "// body", "new_string": pat}, "block", f"Edit adds {pat.splitlines()[0]}")
E("Edit", {"file_path": PW, "old_string": "retries: 0,", "new_string": "retries: 2,"}, "block", "Edit playwright retries 0 -> 2")
E("Edit", {"file_path": PW, "old_string": "timeout: 30_000,", "new_string": "timeout: 60_000,"}, "block", "Edit playwright timeout 30_000 -> 60_000")
E("Edit", {"file_path": PU, "old_string": 'timeoutForSmallTests="1"', "new_string": 'timeoutForSmallTests="10"'}, "block", "Edit phpunit timeout 1 -> 10")
E("MultiEdit", {"file_path": TS, "edits": [{"old_string": "a", "new_string": "b"}, {"old_string": "c", "new_string": "test.skip('x');"}]},
  "block", "MultiEdit: skip in the second edit")
E("MultiEdit", {"file_path": PW, "edits": [{"old_string": "retries: 0", "new_string": "retries: 3"}]}, "block", "MultiEdit playwright retries")
E("Write", {"file_path": "/nonexistent-dir/FooTest.php", "content": "<?php\n$this->markTestSkipped();"}, "block", "Write new file with markTestSkipped")
E("Write", {"file_path": "/nonexistent-dir/phpstan-baseline.neon", "content": "parameters:\n  ignoreErrors: []"}, "block", "Write creates a baseline file")
E("Edit", {"file_path": PHP, "old_string": "$this->markTestSkipped('x');", "new_string": ""}, "allow", "Edit removes markTestSkipped")
E("Edit", {"file_path": TS, "old_string": "test.skip('a', () => {});", "new_string": "test('a', () => {});"}, "allow", "Edit un-skips a test")
E("Edit", {"file_path": TS, "old_string": "test.skip('a', f);\nfoo();", "new_string": "foo();\ntest.skip('a', f);"}, "allow", "Edit moves a skip (count unchanged)")
E("Edit", {"file_path": PHP, "old_string": "return 1;", "new_string": "return 2;"}, "allow", "Edit ordinary php")
E("Edit", {"file_path": "/r/docs/INVARIANTS.md", "old_string": "x", "new_string": "never use markTestSkipped or @phpstan-ignore"}, "allow", "Edit docs mentioning the patterns")
E("Edit", {"file_path": WF, "old_string": "run: make check || true", "new_string": "run: make check"}, "allow", "Edit removes '|| true'")
E("Edit", {"file_path": WF, "old_string": "continue-on-error: true", "new_string": "continue-on-error: false"}, "allow", "Edit continue-on-error -> false")
E("Edit", {"file_path": WF, "old_string": "if: github.ref == 'refs/heads/main'", "new_string": "if: github.event_name == 'push'"}, "allow", "Edit workflow if: condition")
E("Edit", {"file_path": PW, "old_string": "reporter: 'list',\n  retries: 0,", "new_string": "reporter: 'html',\n  retries: 0,"}, "allow", "Edit playwright, numbers unchanged")
E("Edit", {"file_path": PU, "old_string": 'colors="true"', "new_string": 'colors="false"'}, "allow", "Edit phpunit other attribute")
E("MultiEdit", {"file_path": TS, "edits": [{"old_string": "a", "new_string": "b"}]}, "allow", "MultiEdit ordinary")
E("Write", {"file_path": "/nonexistent-dir/ok.ts", "content": "export const a = 1;"}, "allow", "Write ordinary new file")
E("Write", {"file_path": "/nonexistent-dir/phpstan.neon", "content": "parameters:\n  level: max"}, "allow", "Write phpstan.neon without baseline")
E("Read", {"file_path": PHP}, "allow", "non-edit tool is ignored")

E("Edit", {"file_path": "/r/frontend/playwright.config.ts", "old_string": "retries: process.env.CI ? 1 : 0,", "new_string": "retries: process.env.CI ? 5 : 0,"}, "block", "Edit real playwright retries line 1 -> 5")
E("Edit", {"file_path": "/r/frontend/playwright.config.ts", "old_string": "retries: process.env.CI ? 1 : 0,\n  workers: 1,", "new_string": "retries: process.env.CI ? 1 : 0,\n  workers: 2,"}, "allow", "Edit playwright, retries line unchanged")
for pat, path in [("// eslint-disable-next-line no-console", TS), ("// @ts-ignore", TS), ("// @ts-expect-error", TS),
                  ("/** @codeCoverageIgnore */", PHP), ("/** @SuppressWarnings(PHPMD.TooManyMethods) */", PHP)]:
    E("Edit", {"file_path": path, "old_string": "// body", "new_string": pat}, "block", f"Edit adds {pat}")
E("Edit", {"file_path": "/r/backend/phpstan.neon", "old_string": "level: max", "new_string": "level: 5"}, "block", "Edit lowers the PHPStan level")
E("Edit", {"file_path": "/r/backend/phpstan.neon", "old_string": "level: 5", "new_string": "level: max"}, "allow", "Edit raises the PHPStan level")
E("Edit", {"file_path": "/r/backend/phpstan.neon", "old_string": "parameters:", "new_string": "parameters:\n    ignoreErrors:\n        - '#x#'"}, "block", "Edit adds ignoreErrors")
E("Edit", {"file_path": "/r/backend/deptrac.yaml", "old_string": "deptrac:", "new_string": "deptrac:\n  skip_violations: {}"}, "block", "Edit adds deptrac skip_violations")
E("Edit", {"file_path": WF, "old_string": "timeout-minutes: 15", "new_string": "timeout-minutes: 45"}, "block", "Edit bumps timeout-minutes in a workflow")
E("Edit", {"file_path": WF, "old_string": "name: ci", "new_string": "name: ci2"}, "allow", "Edit workflow name only")
JOB = "  build:\n    runs-on: ubuntu-latest\n    timeout-minutes: 15\n    steps: []\n"
for label, old, new, expect in [
        ("raises timeout-minutes 15 -> 16", "timeout-minutes: 15", "timeout-minutes: 16", "block"),
        ("raises one of two timeout-minutes", "timeout-minutes: 10\n  x:\n    timeout-minutes: 30", "timeout-minutes: 10\n  x:\n    timeout-minutes: 45", "block"),
        ("removes timeout-minutes from a job that stays", "    runs-on: x\n    timeout-minutes: 15\n", "    runs-on: x\n", "block"),
        ("makes timeout-minutes an expression", "timeout-minutes: 15", "timeout-minutes: ${{ inputs.t }}", "block"),
        ("lowers timeout-minutes 30 -> 10", "timeout-minutes: 30", "timeout-minutes: 10", "allow"),
        ("adds timeout-minutes to a job without one", "    runs-on: x\n", "    runs-on: x\n    timeout-minutes: 20\n", "allow"),
        ("adds a job with its own timeout-minutes", "  a:\n    timeout-minutes: 15\n", "  a:\n    timeout-minutes: 15\n  b:\n    runs-on: x\n    timeout-minutes: 45\n", "allow"),
        ("deletes a job together with its timeout-minutes", JOB + "  other:\n    runs-on: x\n    timeout-minutes: 5\n", JOB, "allow")]:
    E("Edit", {"file_path": WF, "old_string": old, "new_string": new}, expect, f"Edit {label}")
E("Write", {"file_path": "/nonexistent-dir/.github/workflows/new.yml", "content": "jobs:\n  a:\n    runs-on: x\n    timeout-minutes: 45\n"}, "allow", "Write a new workflow with timeout-minutes")
VT = "/r/frontend/vitest.config.ts"
E("Edit", {"file_path": "/r/frontend/vite.config.ts", "old_string": "testTimeout: 5000", "new_string": "testTimeout: 30000"}, "block", "Edit vite.config testTimeout 5000 -> 30000")
E("Edit", {"file_path": VT, "old_string": "hookTimeout: 10000,", "new_string": "hookTimeout: 60000,"}, "block", "Edit vitest hookTimeout 10000 -> 60000")
E("Edit", {"file_path": VT, "old_string": "retry: 0,", "new_string": "retry: 2,"}, "block", "Edit vitest retry 0 -> 2")
E("MultiEdit", {"file_path": VT, "edits": [{"old_string": "testTimeout: 5000", "new_string": "testTimeout: 15000"}]}, "block", "MultiEdit vitest testTimeout")
E("Edit", {"file_path": "/r/frontend/vite.config.ts", "old_string": "port: 5173,", "new_string": "port: 5174,"}, "allow", "Edit vite.config port")
E("Edit", {"file_path": "/r/frontend/vite.config.ts", "old_string": "plugins: [vue()],", "new_string": "plugins: [vue(), x()],"}, "allow", "Edit vite.config plugins")
for pat in ("test.describe.only('a', () => {});", "it.concurrent.only('a', () => {});", "describe.only('a', () => {});",
            "test.describe.serial.only('a', () => {});"):
    E("Edit", {"file_path": TS, "old_string": "// body", "new_string": pat}, "block", f"Edit adds {pat.split('(')[0]}")
for pat, path in (("const one = list.only(1);", "/r/frontend/src/util.ts"), ("const one = list.only(['a']);", "/r/frontend/src/App.vue"),
                  ("$one = $collection->only(['a']);", PHP), ("const one = Item.only(1);", "/r/frontend/src/util.js")):
    E("Edit", {"file_path": path, "old_string": "// body", "new_string": pat}, "allow", f"Edit adds application code {pat}")

# ---- check_edited ----------------------------------------------------------------------------
POSTCASES: list[tuple[str, str, str, str]] = []  # (label, filename, content, expect)


def P(label: str, name: str, content: str, expect: str) -> None:
    POSTCASES.append((label, name, content, expect))


P("php syntax error", "bad.php", "<?php\nfunction (", "block")
P("php fine", "ok.php", "<?php\necho 1;\n", "allow")
P("json syntax error", "bad.json", '{"a": }', "block")
P("json fine", "ok.json", '{"a": 1}', "allow")
P("json with a trailing comma is still an error", "frontend/package.json", '{"a": 1,}', "block")
P("json with a comment is still an error", "frontend/data.json", '{"a": 1 // x\n}', "block")
P("tsconfig with comments and trailing commas", "frontend/tsconfig.app.json",
  '{\n  // why\n  "a": "http://x/y", /* c */\n  "b": [1, 2,],\n}\n', "allow")
P("tsconfig.json with a plain object", "frontend/tsconfig.json", '{"files": []}', "allow")
P("tsconfig with a real syntax error", "frontend/tsconfig.node.json", '{"a": }', "block")
P("vscode settings with a comment", ".vscode/settings.json", '{\n  // x\n  "a": 1,\n}\n', "allow")
P("sh syntax error", "bad.sh", "if true; then\n", "block")
P("sh fine", "ok.sh", "echo ok\n", "allow")
P("python syntax error", "bad.py", "def f(:\n", "block")
P("python fine", "ok.py", "x = 1\n", "allow")
P("yaml syntax error", "bad.yml", "a: [1, 2\nb: : :", "block")
P("yaml with a symfony tag", "ok.yaml", "a: !php/const Foo::BAR\n", "allow")
P("plain text is not checked", "notes.txt", "def f(:", "allow")
P("ADR reminder on a sensitive path", "backend/src/Acl/Thing.php", "<?php\necho 1;\n", "allow+ADR required")
P("no reminder elsewhere", "backend/src/Catalog/Thing.php", "<?php\necho 1;\n", "allow-quiet")


# ---- runner ------------------------------------------------------------------------------------
def clean_env(extra: dict | None = None) -> dict:
    env = {"PATH": os.environ.get("PATH", "/usr/bin:/bin"), "HOME": SCRATCH, "CLAUDE_PROJECT_DIR": ROOT,
           "GUARD_TEST_BRANCH": "fd-0/test", "PYTHONDONTWRITEBYTECODE": "1"}
    env.update(extra or {})
    return env


def run_hook(hook: str, payload: dict | str, env: dict) -> subprocess.CompletedProcess:
    data = payload if isinstance(payload, str) else json.dumps(payload)
    # GUARDS_DIR comes from the environment on purpose: pointing it at a copy of the hooks is the
    # negative control described in the module docstring. The argv is a list (no shell), the caller
    # is the developer or CI itself, and this file is test code that never ships.
    # nosemgrep: python.lang.security.audit.dangerous-subprocess-use-tainted-env-args.dangerous-subprocess-use-tainted-env-args
    return subprocess.run([sys.executable, os.path.join(GUARDS_DIR, hook)], input=data, capture_output=True, text=True,
                          env=env, timeout=30, check=False)


def hook_argv(hook: dict) -> list[str]:
    """The argv Claude Code starts for a hook entry: "command" + "args", or a shell-style "command" line."""
    def sub(x: str) -> str:
        return x.replace("${CLAUDE_PROJECT_DIR}/bin/claude-guards", GUARDS_DIR).replace("${CLAUDE_PROJECT_DIR}", ROOT)
    if "args" in hook:
        return [sub(hook["command"])] + [sub(a) for a in hook["args"]]
    return [sub(x) for x in shlex.split(hook["command"])]


def wiring(report) -> None:
    with open(os.path.join(ROOT, ".claude", "settings.json"), encoding="utf-8") as fh:
        hooks = json.load(fh).get("hooks", {})
    expected = {  # (event, matcher) -> (script, onFailure must be "block", payload that must block, payload that must pass)
        ("PreToolUse", "Bash|Monitor"): (BASH, True, {"tool_name": "Monitor", "tool_input": {"command": "ssh host"}},
                                 {"tool_name": "Bash", "tool_input": {"command": "git status -sb"}}),
        ("PreToolUse", "Edit|Write|MultiEdit"): (EDIT, True, {"tool_name": "Edit", "tool_input": {
            "file_path": "/r/frontend/e2e/a.spec.ts", "old_string": "x", "new_string": "test.skip('a', () => {});"}},
            {"tool_name": "Edit", "tool_input": {"file_path": "/r/frontend/e2e/a.spec.ts", "old_string": "x", "new_string": "y"}}),
    }
    found: dict[tuple[str, str], list[dict]] = {}
    for event, groups in hooks.items():
        for group in groups:
            found.setdefault((event, group.get("matcher", "")), []).extend(group.get("hooks", []))
    for key, (script, must_block, bad, good) in expected.items():
        label = f"settings.json {key[0]} {key[1]}"
        entries = [h for h in found.get(key, []) if h.get("type") == "command" and os.path.basename(hook_argv(h)[-1]) == script]
        report(len(entries) == 1, script, "wired", f"{label} runs {script} exactly once")
        if len(entries) != 1:
            continue
        hook = entries[0]
        report(hook.get("onFailure") == "block", script, "block", f'{label} has "onFailure": "block" (a crash or a missing interpreter must not allow)')
        argv = hook_argv(hook)
        for payload, want in ((bad, 2), (good, 0)):
            r = subprocess.run(argv, input=json.dumps(payload), capture_output=True, text=True, env=clean_env(), timeout=30, check=False)
            report(r.returncode == want, script, "block" if want == 2 else "allow", f"{label}: configured command line {'blocks' if want == 2 else 'allows'} its sample",
                   f"rc={r.returncode} stderr={r.stderr.strip()[:120]!r}")
        # No interpreter: the spawn fails. Claude Code only treats that as a block because of onFailure=block.
        empty = os.path.join(SCRATCH, "empty-path")
        os.makedirs(empty, exist_ok=True)
        try:
            r = subprocess.run(argv, input=json.dumps(good), capture_output=True, text=True, env=clean_env({"PATH": empty}), timeout=30, check=False)
            failed_spawn = r.returncode not in (0, 2)
        except OSError:
            failed_spawn = True
        report(failed_spawn, script, "fail", f"{label}: without an interpreter on PATH the command line fails, it does not answer")
        # The script crashes before it can answer (a broken import): exit 1 is neither allow (0) nor block (2).
        # Claude Code counts that as a hook failure, and onFailure=block turns it into a block.
        crash = os.path.join(SCRATCH, "crash")
        os.makedirs(crash, exist_ok=True)
        with open(os.path.join(crash, "json.py"), "w", encoding="utf-8") as fh:
            fh.write("raise ImportError('simulated crash')\n")
        r = subprocess.run(argv, input=json.dumps(good), capture_output=True, text=True, env=clean_env({"PYTHONPATH": crash}), timeout=30, check=False)
        report(r.returncode not in (0, 2), script, "fail", f"{label}: a crash on startup is a failure, not an allow", f"rc={r.returncode}")
    post = [h for h in found.get(("PostToolUse", "Edit|Write|MultiEdit"), []) if os.path.basename(hook_argv(h)[-1]) == POST]
    report(len(post) == 1, POST, "wired", "settings.json PostToolUse Edit|Write|MultiEdit runs check_edited.py exactly once")
    if len(post) == 1:
        bad_json = os.path.join(SCRATCH, "wired-bad.json")
        with open(bad_json, "w", encoding="utf-8") as fh:
            fh.write('{"a": }')
        r = subprocess.run(hook_argv(post[0]), input=json.dumps({"tool_name": "Write", "tool_input": {"file_path": bad_json}}),
                           capture_output=True, text=True, env=clean_env(), timeout=30, check=False)
        report(r.returncode == 2, POST, "block", "settings.json: the configured check_edited command line reports a syntax error", f"rc={r.returncode}")
    for h in (x for hs in found.values() for x in hs):
        script = hook_argv(h)[-1]
        report(os.path.isfile(script), os.path.basename(script), "exists", f"settings.json hook script exists: {os.path.basename(script)}")


def main() -> int:
    passed = failed = 0

    def report(ok: bool, hook: str, expect: str, label: str, detail: str = "") -> None:
        nonlocal passed, failed
        passed += ok
        failed += not ok
        shown = label.replace("\n", "\\n")
        if len(shown) > 110:
            shown = shown[:107] + "..."
        print(f"{'ok  ' if ok else 'FAIL'} {hook:<15} {expect:<6} {shown}" + (f"\n       {detail}" if detail and not ok else ""))

    for c in cases:
        payload = {"hook_event_name": "PreToolUse", "tool_name": c["tool"], "tool_input": c["ti"]}
        r = run_hook(c["hook"], payload, clean_env(c["env"]))
        got = "block" if r.returncode == 2 else ("allow" if r.returncode == 0 else f"exit{r.returncode}")
        ok = got == c["expect"] and (got != "block" or r.stderr.strip() != "")
        report(ok, c["hook"], c["expect"], c["label"], f"got {got}; stderr={r.stderr.strip()[:160]!r}")

    # fail closed on garbage input; the PostToolUse hook fails open
    for hook in (BASH, EDIT):
        r = run_hook(hook, "this is not json", clean_env())
        report(r.returncode == 2, hook, "block", "invalid JSON input fails closed")
    r = run_hook(POST, "this is not json", clean_env())
    report(r.returncode == 0, POST, "allow", "invalid JSON input fails open")

    # Write over an existing file compares with what is on disk
    existing = os.path.join(SCRATCH, "ExistingTest.php")
    with open(existing, "w", encoding="utf-8") as fh:
        fh.write("<?php\n$this->markTestSkipped('old');\n")
    r = run_hook(EDIT, {"tool_name": "Write", "tool_input": {"file_path": existing, "content": "<?php\necho 1;\n"}}, clean_env())
    report(r.returncode == 0, EDIT, "allow", "Write removes an existing skip (compared with disk)")
    r = run_hook(EDIT, {"tool_name": "Write", "tool_input": {"file_path": existing, "content": "<?php\n$this->markTestSkipped('a');\n$this->markTestSkipped('b');\n"}}, clean_env())
    report(r.returncode == 2, EDIT, "block", "Write adds a second skip to an existing file")

    # check_edited works on a temp project that carries the real bin/require-adr
    proj = os.path.join(SCRATCH, "proj")
    os.makedirs(os.path.join(proj, "bin"))
    with open(os.path.join(ROOT, "bin", "require-adr"), encoding="utf-8") as src, open(os.path.join(proj, "bin", "require-adr"), "w", encoding="utf-8") as dst:
        dst.write(src.read())
    try:
        import yaml  # noqa: F401
        have_yaml = True
    except ImportError:
        have_yaml = False
    for label, name, content, expect in POSTCASES:
        if name.endswith((".yml", ".yaml")) and not have_yaml:
            print(f"skip {POST:<15} {expect:<6} {label} (PyYAML not installed)")
            continue
        if name.endswith(".php") and expect == "block" and not shutil.which("php"):
            print(f"skip {POST:<15} {expect:<6} {label} (php not installed)")
            continue
        path = os.path.join(proj, name)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w", encoding="utf-8") as fh:
            fh.write(content)
        r = run_hook(POST, {"hook_event_name": "PostToolUse", "tool_name": "Write", "tool_input": {"file_path": path}}, clean_env({"CLAUDE_PROJECT_DIR": proj}))
        if expect == "block":
            ok = r.returncode == 2 and r.stderr.strip() != ""
        elif expect == "allow":
            ok = r.returncode == 0
        elif expect == "allow-quiet":
            ok = r.returncode == 0 and r.stdout.strip() == ""
        else:
            needle = expect.split("+", 1)[1]
            ok = r.returncode == 0 and needle in r.stdout
        report(ok, POST, expect.split("+")[0], label, f"rc={r.returncode} stdout={r.stdout.strip()[:120]!r} stderr={r.stderr.strip()[:120]!r}")
    r = run_hook(POST, {"tool_name": "Write", "tool_input": {"file_path": os.path.join(proj, "missing.php")}}, clean_env({"CLAUDE_PROJECT_DIR": proj}))
    report(r.returncode == 0, POST, "allow", "a file that does not exist is ignored")

    # Wiring: run the hook command lines that .claude/settings.json really configures, not the scripts
    # by name. Catches a typo in a path, a renamed script, a lost onFailure and a hook that is not wired.
    wiring(report)

    print(f"\n{passed} passed, {failed} failed")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
