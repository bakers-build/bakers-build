#!/usr/bin/env bash
# <designbook-cli-arg>…: runs the Designbook CLI with the theme as cwd, in the ticket VM (browser
# commands, Storybook) or in DDEV's web container (drush, a shared Storybook) through the `ddev`
# tool (WORKFLOW.md › bb-phase-provision). A `@json:<file>` argument becomes that theme-relative file's content. With OUT set,
# stdout goes to that theme-relative file and only its path, size and the exit status are printed.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../web/themes/custom/bb_theme" || exit 1
args=()
for arg in "$@"; do
  if [[ "$arg" == @json:* ]]; then args+=("$(cat -- "${arg#@json:}")") || exit 1; else args+=("$arg"); fi
done
[ -n "${OUT:-}" ] || exec npx storybook-addon-designbook "${args[@]}"
mkdir -p "$(dirname "$OUT")"
npx storybook-addon-designbook "${args[@]}" > "$OUT"; status=$?
echo "$OUT ($(wc -c < "$OUT") bytes, exit $status)"
exit "$status"
