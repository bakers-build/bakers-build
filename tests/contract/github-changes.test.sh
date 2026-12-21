#!/usr/bin/env bash
# When scripts/ci/github-changes.sh lets the test jobs of checks.yml skip. Real git history, stub `gh`.
set -uo pipefail

SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/scripts/ci/github-changes.sh"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
failures=0

# Answers the runs and artifacts requests with $RUNS and $ARTIFACTS, applying the caller's --jq filter.
mkdir "$work/bin"
cat > "$work/bin/gh" <<'GH'
#!/usr/bin/env bash
[ -z "${GH_FAILS:-}" ] || exit 1
case "$2" in
  */artifacts*) body="$ARTIFACTS" ;;
  *"head_sha=$NEXT_SHA&"*"branch=next&event=push&status=success"*) body="$RUNS" ;;
  *) body='{"workflow_runs":[]}' ;;
esac
[ "$3" = --jq ] && jq -r "$4" <<<"$body"
GH
chmod +x "$work/bin/gh"

git init -q -b main "$work/repo"
cd "$work/repo" || exit 1
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.invalid GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.invalid
mkdir docs src
echo a > docs/page.md; echo a > src/code
git add . && git commit -qm base
base="$(git rev-parse HEAD)"

# merge <branch> <command>: a branch off base that ran <command>, merged as GitHub's PR ref is.
merge() {
  git checkout -qB "$1" "$base" && eval "$2" && git add -A && git commit -qm "$1"
  git checkout -q --detach "$base" && git merge -q --no-ff -m "merge $1" "$1" && git tag "m-$1"
}
merge docs 'echo b > docs/page.md'
merge mixed 'echo b > docs/page.md; echo b > src/code'
merge code 'echo b > src/code'
merge moved 'git mv src/code docs/code'
merge lookalike 'mkdir -p src/docs docs-other; echo b > src/docs/x; echo b > docs-other/x'
# main got a hotfix that next lacks, so the merge differs from the tested next tree.
git checkout -q --detach "$base" && echo hotfix > src/hotfix && git add . && git commit -qm hotfix
git merge -q --no-ff -m 'merge after hotfix' code && git tag m-hotfix

NEXT_SHA="$(git rev-parse code)"
RUNS='{"workflow_runs":[{"id":7}]}'
ARTIFACTS='{"artifacts":[{"name":"image-gate-evidence","expired":false},{"name":"verified-images-1","expired":false}]}'
export NEXT_SHA RUNS ARTIFACTS

# expect <true|false> <case> <checked-out ref> <event> <PR base> <ref name> [VAR=value...]
expect() {
  local want="$1" name="$2" ref="$3" event="$4" base_ref="$5" ref_name="$6" got
  shift 6
  git checkout -q --detach "$ref"
  got="$(env PATH="$work/bin:$PATH" GITHUB_REPOSITORY=o/r GITHUB_EVENT_NAME="$event" GITHUB_BASE_REF="$base_ref" \
    GITHUB_REF_NAME="$ref_name" "$@" bash "$SCRIPT" 2>/dev/null)"
  if [ "$got" = "tests=$want" ]; then
    printf 'PASS %s\n' "$name"
  else
    printf 'FAIL %s: expected tests=%s, got %s\n' "$name" "$want" "${got:-nothing}"
    failures=$((failures + 1))
  fi
}

expect false 'PR with docs only' m-docs pull_request next 1/merge
expect true 'PR with docs and code' m-mixed pull_request next 1/merge
expect true 'PR with code only' m-code pull_request next 1/merge
expect true 'PR that moves code into docs' m-moved pull_request next 1/merge
expect true 'PR with paths that only look like docs' m-lookalike pull_request next 1/merge
expect false 'release PR whose tree passed on next' m-code pull_request main 1/merge
expect true 'release PR whose tree differs from next' m-hotfix pull_request main 1/merge
expect false 'push to main whose tree passed on next' m-code push '' main
expect true 'push to main whose tree differs from next' m-hotfix push '' main
expect true 'push to main without a second parent' code push '' main
expect true 'push to main when gh fails' m-code push '' main GH_FAILS=1
expect true 'push to main without a green next run' m-code push '' main 'RUNS={"workflow_runs":[]}'
expect true 'push to main when the next images are expired' m-code push '' main \
  'ARTIFACTS={"artifacts":[{"name":"verified-images-1","expired":true}]}'
expect true 'push to next, docs only' m-docs push '' next
expect true 'push to next, tested tree' m-code push '' next
expect true 'manual dispatch' m-code workflow_dispatch '' main

[ "$failures" -eq 0 ] || { printf '%d case(s) failed\n' "$failures"; exit 1; }
printf 'all cases passed\n'
