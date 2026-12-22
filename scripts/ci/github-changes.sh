#!/usr/bin/env bash
# Prints `tests=false` when checks.yml may skip its test jobs, else (any error included) `tests=true`:
# a PR that changes only docs/, or a release to main whose tree passed on `next` with images to deploy.
set -uo pipefail
# HEAD is a merge of the PR head or, on main, of the released next commit: HEAD^2.
reusable() {
  [ "$(git rev-parse 'HEAD^{tree}')" = "$(git rev-parse 'HEAD^2^{tree}')" ] &&
    bash "$(dirname "${BASH_SOURCE[0]}")/github-next-images.sh" "$(git rev-parse 'HEAD^2')" >&2
}
tests=true
if git rev-parse -q --verify 'HEAD^2' >/dev/null; then
  case "$GITHUB_EVENT_NAME:${GITHUB_BASE_REF:-$GITHUB_REF_NAME}" in
    pull_request:main | push:main) if reusable; then tests=false; fi ;;
  esac
  if [ "$GITHUB_EVENT_NAME" = pull_request ] && git diff --quiet 'HEAD^1' HEAD -- . ':(exclude)docs'; then
    tests=false
  fi
fi
echo "tests=$tests"
