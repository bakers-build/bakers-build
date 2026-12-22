#!/usr/bin/env bash
# Prints `<run id> <attempt>` of the tested images that the green `next` push run of commit $1 exported.
# Fails when there is no such run or its images are gone.
set -euo pipefail
runs="repos/$GITHUB_REPOSITORY/actions"
run=$(gh api "$runs/workflows/checks.yml/runs?head_sha=$1&branch=next&event=push&status=success" \
  --jq '.workflow_runs[0].id // empty')
test -n "$run"
# The artifact names the attempt that built it; a rerun of other failed jobs raises only the run's attempt.
attempt=$(gh api "$runs/runs/$run/artifacts?per_page=100" \
  --jq '[.artifacts[] | select(.expired | not) | .name | select(startswith("verified-images-")) | ltrimstr("verified-images-") | tonumber] | max // empty')
test -n "$attempt"
echo "$run $attempt"
