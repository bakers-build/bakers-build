#!/usr/bin/env bash
# <designbook-cli-arg>…: runs the Designbook CLI in the web container for `provision_exec designbook`
# (.bakers/provision.sh checks every argument first). A `@json:<file>` argument becomes that
# theme-relative file's content, so JSON never has to pass the wrapper's `safe` check. With OUT set,
# stdout goes to that theme-relative file and only its path, size and the exit status are printed.
set -uo pipefail
cd /var/www/html/web/themes/custom/bb_theme || exit 1
args=()
for arg in "$@"; do
  if [[ "$arg" == @json:* ]]; then args+=("$(cat -- "${arg#@json:}")") || exit 1; else args+=("$arg"); fi
done
[ -n "${OUT:-}" ] || exec npx storybook-addon-designbook "${args[@]}"
mkdir -p "$(dirname "$OUT")"
npx storybook-addon-designbook "${args[@]}" > "$OUT"; status=$?
echo "$OUT ($(wc -c < "$OUT") bytes, exit $status)"
exit "$status"
