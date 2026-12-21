#!/usr/bin/env bash
set -euo pipefail
# Run inside an agent run, the conductor's own variables must not steer the scripts under test.
unset BAKERS_WORKTREE_PATH BAKERS_RUNTIME_ISOLATES BAKERS_BRANCH_NAME WORKSPACE_ROOT

# `.ddev/commands/host/provision` reuses a ready site, starts a stopped one and installs a missing
# or different one. A fake `ddev` on PATH logs its calls; a local HTTP server stands in for the site.

root="$(git rev-parse --show-toplevel)"
script="$root/.ddev/commands/host/provision"
work="$(mktemp -d)"
server_pid=
cleanup() { [ -z "$server_pid" ] || kill "$server_pid" 2>/dev/null || true; rm -rf "$work"; }
trap cleanup EXIT

mkdir -p "$work/bin"
cat > "$work/bin/ddev" <<'EOF'
#!/bin/bash
echo "$*" >> "$STATE/calls"
case "$1" in
  describe)
    [ -f "$STATE/status" ] || { echo 'no project' >&2; exit 1; }
    printf '{"raw":{"status":"%s","primary_url":"%s","approot":"%s"}}\n' "$(cat "$STATE/status")" "$URL" "$APPROOT" ;;
  # DDEV runs the resolved project's copy of the command in its approot.
  provision) shift; cd "$APPROOT" && DDEV_APPROOT="$APPROOT" bash .ddev/commands/host/provision "$@" ;;
  config) echo 'rewritten' > .ddev/config.yaml ;;
  start) echo running > "$STATE/status" ;;
  stop) echo stopped > "$STATE/status" ;;
  init)
    if [ -f "$STATE/init-fails" ]; then echo 'init broke'; exit 2; fi
    echo running > "$STATE/status" ;;
esac
EOF
chmod +x "$work/bin/ddev"

echo 200 > "$work/http-code"
CODE_FILE="$work/http-code" node -e '
const fs = require("node:fs");
const server = require("node:http").createServer((_, res) => {
  res.statusCode = Number(fs.readFileSync(process.env.CODE_FILE, "utf8")); res.end();
});
server.listen(0, "127.0.0.1", () => console.log(server.address().port));
' > "$work/port" &
server_pid=$!
for _ in $(seq 50); do [ -s "$work/port" ] && break; sleep 0.1; done
export URL="http://127.0.0.1:$(cat "$work/port")"

failures=0
fail() { echo "FAIL $case: $*"; failures=$((failures + 1)); }

# arrange <status|-> <marker|-> <http code>; then run <provider>; sets $out and $rc.
arrange() {
  export STATE="$work/state"
  rm -rf "$STATE" "$work/app"; mkdir -p "$STATE" "$work/app/.ddev/.bakers-test"; : > "$STATE/calls"
  [ "$1" = - ] || echo "$1" > "$STATE/status"
  [ "$2" = - ] || echo "$2" > "$work/app/.ddev/.bakers-test/profile"
  echo "$3" > "$work/http-code"
  export APPROOT="$work/app"
}
run() {
  rc=0
  out="$(cd "$work/app" && DDEV_APPROOT="$work/app" PATH="$work/bin:$PATH" bash "$script" --provider "$1" 2>&1)" || rc=$?
}
calls() { grep -cE "^$1" "$STATE/calls" || true; }
marker() { cat "$work/app/.ddev/.bakers-test/profile" 2>/dev/null || true; }

case=ready; arrange running recipe-test 200; run recipe-test
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(calls 'start|init')" = 0 ] || fail "ran setup: $(cat "$STATE/calls")"
grep -qF "ready $URL" <<<"$out" || fail "no ready URL: $out"

case=stopped; arrange stopped recipe-test 200; run recipe-test
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(calls start)" = 1 ] && [ "$(calls init)" = 0 ] || fail "calls: $(cat "$STATE/calls")"
grep -qF "started $URL" <<<"$out" || fail "no started URL: $out"

case=missing; arrange - - 200; run recipe-test
[ "$rc" = 0 ] || fail "exit $rc: $out"
grep -qx 'init --provider recipe-test' "$STATE/calls" || fail "no init: $(cat "$STATE/calls")"
[ "$(marker)" = recipe-test ] || fail "marker: $(marker)"
grep -qF "installed $URL" <<<"$out" || fail "no installed URL: $out"

case=other-profile; arrange running existing-config 200; run recipe-test
[ "$rc" = 0 ] || fail "exit $rc: $out"
grep -qx 'init --provider recipe-test' "$STATE/calls" || fail "no init: $(cat "$STATE/calls")"
[ "$(marker)" = recipe-test ] || fail "marker: $(marker)"

case=init-fails; arrange running existing-config 200; touch "$STATE/init-fails"; run recipe-test
[ "$rc" != 0 ] || fail 'exit 0'
grep -q 'init broke' <<<"$out" || fail "output lost: $out"
[ -z "$(marker)" ] || fail "marker left: $(marker)"

case=url-500; arrange - - 500; run recipe-test
[ "$rc" != 0 ] || fail "exit 0: $out"

case=no-provider; arrange - - 200; rc=0
out="$(cd "$work/app" && PATH="$work/bin:$PATH" bash "$script" 2>&1)" || rc=$?
[ "$rc" != 0 ] || fail 'exit 0'

# hook <name> <profile|->: a hook command from .bakers/project.config.js, run in a git worktree
# nested in the ready site $work/app, where deps are stubbed; sets $out and $rc.
hook() {
  local tree="$work/app/wt"
  rm -rf "$tree"; mkdir -p "$tree/.bakers/scripts" "$tree/.ddev/commands/host"
  git -C "$tree" init -q; cp "$script" "$tree/.ddev/commands/host/"
  cp "$root/.bakers/provision.sh" "$tree/.bakers/"
  printf '#!/bin/bash\n' > "$tree/.bakers/scripts/worktree-deps.sh"
  cp "$root/.bakers/scripts/ddev-own-project.sh" "$tree/.bakers/scripts/" 2>/dev/null || true
  local cmd
  cmd="$(cd "$root" && node --input-type=module -e '
const { hooks } = (await import("./.bakers/project.config.js")).default;
console.log(process.argv[2] === "-" ? hooks[process.argv[1]] : hooks[process.argv[1]][process.argv[2]]);
' "$1" "$2")"
  rc=0
  out="$(cd "$tree" && PATH="$work/bin:$PATH" bash -c "$cmd" 2>&1)" || rc=$?
}

# An unregistered worktree makes DDEV resolve the registered parent; its ready site is not ours.
for profile in recipe-test existing-config existing-config-fresh conductor-e2e; do
  case="parent-project $profile"; arrange running "$profile" 200
  mkdir -p "$work/app/.ddev/commands/host"; cp "$script" "$work/app/.ddev/commands/host/"
  hook provision_up "$profile"
  [ "$rc" != 0 ] || fail "exit 0: $out"
  grep -qF "$work/app" <<<"$out" || fail "parent approot not named: $out"
  [ "$(calls 'provision|init|start')" = 0 ] || fail "ran setup: $(cat "$STATE/calls")"
done
case=own-project; arrange running - 200; export APPROOT="$work/app/wt"; hook provision_up recipe-test
[ "$rc" = 0 ] && grep -qx 'provision --provider recipe-test' "$STATE/calls" || fail "exit $rc, calls: $(cat "$STATE/calls"): $out"
case=parent-project-delete; arrange running - 200; hook after_done -
[ "$(calls delete)" = 0 ] || fail "deleted the parent: $(cat "$STATE/calls")"

# A new worktree registers its own project on creation and keeps the tracked config.yaml.
case=register; tree="$work/register"
mkdir -p "$tree/.bakers/scripts" "$tree/.ddev" "$tree/.bakers"
cp "$root/.bakers/scripts/setup-worktree.mjs" "$tree/.bakers/scripts/"; cp "$root/.bakers/scripts/worktree-post.sh" "$tree/.bakers/scripts/"
printf 'name: bakers\n# kept\n' > "$tree/.ddev/config.yaml"; touch "$tree/.bakers/.worktree-post-done"
git -C "$tree" init -q; STATE="$work/state"; : > "$STATE/calls"; rc=0
out="$(cd "$tree" && PATH="$work/bin:$PATH" bash .bakers/scripts/worktree-post.sh 2>&1)" || rc=$?
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(cat "$STATE/calls")" = 'config --auto' ] || fail "calls: $(cat "$STATE/calls")"
[ "$(cat "$tree/.ddev/config.yaml")" = "$(printf 'name: bakers\n# kept')" ] || fail 'config.yaml rewritten'

# Under an isolating runtime the bootstrap builds nothing on the host: the run owns bakers-cli/.
case=register-isolated; rm "$tree/.bakers/.worktree-post-done"
printf '#!/bin/bash\necho "setup $*" >> "%s"\n' "$work/setup-calls" > "$tree/.bakers/scripts/setup-test-project.sh"
: > "$work/setup-calls"; rc=0
out="$(cd "$tree" && BAKERS_RUNTIME_ISOLATES=1 WORKSPACE_ROOT="$work" PATH="$work/bin:$PATH" bash .bakers/scripts/worktree-post.sh 2>&1)" || rc=$?
[ "$rc" = 0 ] && [ ! -s "$work/setup-calls" ] || fail "exit $rc, host setup ran: $(cat "$work/setup-calls"): $out"
rm "$tree/.bakers/.worktree-post-done"; rc=0
out="$(cd "$tree" && PATH="$work/bin:$PATH" bash .bakers/scripts/worktree-post.sh 2>&1)" || rc=$?
[ "$rc" = 0 ] && grep -qx 'setup --workspace-only' "$work/setup-calls" || fail "exit $rc, runtime-host no longer sets the playground up: $out"

# The fixed entry point dispatches only the declared profiles, preserving order and failure status.
case=provision-dispatch
provision_tree="$work/dispatch"
mkdir -p "$provision_tree/.bakers/scripts" "$provision_tree/bin"
cp "$root/.bakers/provision.sh" "$provision_tree/.bakers/"
for name in worktree-deps ddev-own-project docs-preview conductor-e2e; do
  cat > "$provision_tree/.bakers/scripts/$name.sh" <<'EOF'
#!/bin/bash
printf '%s%s\n' "$(basename "$0")" "${*:+ $*}" >> "$TRACE"
[ "${FAIL_COMMAND:-}" != "$(basename "$0")" ] || exit 29
EOF
done
cat > "$provision_tree/bin/ddev" <<'EOF'
#!/bin/bash
echo "ddev $*" >> "$TRACE"
[ "${FAIL_COMMAND:-}" != ddev ] || exit 29
EOF
chmod +x "$provision_tree/bin/ddev"
export TRACE="$provision_tree/trace"
dispatch() {
  : > "$TRACE"; rc=0
  out="$(cd "$provision_tree" && PATH="$provision_tree/bin:$PATH" bash .bakers/provision.sh "$@" 2>&1)" || rc=$?
}
while IFS='|' read -r profile expected; do
  case="provision-dispatch $profile"
  command="$(cd "$root" && node --input-type=module -e 'console.log((await import("./.bakers/project.config.js")).default.hooks.provision_up[process.argv[1]])' "$profile")"
  [ "$command" = "bash .bakers/provision.sh $profile" ] || fail "unstable entry point: $command"
  dispatch "$profile"
  [ "$rc" = 0 ] || fail "exit $rc: $out"
  [ "$(paste -sd ';' "$TRACE")" = "$expected" ] || fail "calls: $(cat "$TRACE")"
done <<'EOF'
deps|worktree-deps.sh --all
docs-preview|worktree-deps.sh --all;docs-preview.sh
conductor-e2e|worktree-deps.sh --all;ddev-own-project.sh;ddev provision --provider recipe-test;conductor-e2e.sh
conductor-e2e-stop|conductor-e2e.sh stop
conductor-e2e-start|conductor-e2e.sh start
recipe-test|worktree-deps.sh;ddev-own-project.sh;ddev provision --provider recipe-test
existing-config|worktree-deps.sh;ddev-own-project.sh;ddev provision --provider existing-config
existing-config-fresh|worktree-deps.sh;ddev-own-project.sh;ddev init --provider existing-config
EOF
case=provision-invalid-profile
for profile in '' unknown 'recipe-test; touch bad'; do
  dispatch "$profile"
  [ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail "invalid profile ran actions: $profile: $out"
done
dispatch
[ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail 'missing profile ran actions'
dispatch deps extra
[ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail 'extra arguments ran actions'
for failed in worktree-deps.sh ddev-own-project.sh ddev; do
  case="provision-failure $failed"
  export FAIL_COMMAND="$failed"
  dispatch conductor-e2e
  unset FAIL_COMMAND
  [ "$rc" = 29 ] || fail "failure status lost: $rc: $out"
  case "$failed" in
    worktree-deps.sh) expected='worktree-deps.sh --all' ;;
    ddev) expected='ddev provision --provider recipe-test' ;;
    *) expected="$failed" ;;
  esac
  [ "$(tail -n1 "$TRACE")" = "$expected" ] || fail "continued after failure: $(cat "$TRACE")"
done

# provision_exec keys: each key is one fixed command in the web container; keys that take args pass
# only checked arguments, unchanged and never through a shell.
case=provision-exec
cat > "$provision_tree/bin/ddev" <<'EOF'
#!/bin/bash
echo "ddev $# $*" >> "$TRACE"
[ "${FAIL_COMMAND:-}" != ddev ] || { echo 'ddev broke'; exit 29; }
case "$1" in
  describe) [ -e "$TRACE.stopped" ] || printf '{"raw":{"status":"running","primary_url":"https://x.ddev.site"}}\n' ;;
  start) rm -f "$TRACE.stopped" ;;
esac
EOF
entries="$(cd "$root" && node --input-type=module -e 'const e = (await import("./.bakers/project.config.js")).default.hooks.provision_exec; for (const [k, v] of Object.entries(e)) console.log(`${k}|${typeof v === "string" ? v : `${v.command}${v.args ? "|args=true" : ""}`}`)')"
[ "$entries" = "$(printf '%s\n' \
  'phpcs|bash .bakers/provision.sh exec phpcs' \
  'phpmd|bash .bakers/provision.sh exec phpmd' \
  'phpstan|bash .bakers/provision.sh exec phpstan' \
  'phpunit|bash .bakers/provision.sh exec phpunit|args=true' \
  'phpunit-mariadb|bash .bakers/provision.sh exec phpunit-mariadb|args=true' \
  'paratest|bash .bakers/provision.sh exec paratest|args=true' \
  'uli|bash .bakers/provision.sh exec uli|args=true' \
  'playwright|bash .bakers/provision.sh exec playwright|args=true' \
  'playwright-cli|bash .bakers/provision.sh exec playwright-cli|args=true' \
  'designbook|bash .bakers/provision.sh exec designbook|args=true' \
  'playground-ticket|bash .bakers/provision.sh exec playground-ticket|args=true' \
  'down|bash .bakers/provision.sh exec down')" ] || fail "unstable entry points: $entries"
dispatch exec phpcs
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 4 exec --raw -- .ddev/commands/web/phpcs' ] || fail "calls: $(cat "$TRACE")"
dispatch exec phpunit -- web/modules/custom/a/tests/ATest.php web/modules/custom/b/tests/BTest.php
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 7 exec --raw -- ./vendor/bin/phpunit --configuration=phpunit.xml web/modules/custom/a/tests/ATest.php web/modules/custom/b/tests/BTest.php' ] || fail "calls: $(cat "$TRACE")"
dispatch exec phpunit-mariadb -- web/modules/custom/a/tests/ATest.php
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 8 exec --raw -- env SIMPLETEST_DB=mysql://db:db@db/db ./vendor/bin/phpunit --configuration=phpunit.xml web/modules/custom/a/tests/ATest.php' ] || fail "calls: $(cat "$TRACE")"
dispatch exec paratest -- unit-kernel
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 9 exec --raw -- ./vendor/bin/paratest --configuration=phpunit.xml --processes 4 --testsuite unit-kernel' ] || fail "calls: $(cat "$TRACE")"
dispatch exec paratest -- web/modules/custom/a/tests
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 8 exec --raw -- ./vendor/bin/paratest --configuration=phpunit.xml --processes 4 web/modules/custom/a/tests' ] || fail "calls: $(cat "$TRACE")"
dispatch exec uli -- north-lead https://x.ddev.site
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 9 exec --raw -- drush uli --name north-lead --uri https://x.ddev.site' ] || fail "calls: $(cat "$TRACE")"
dispatch exec playground-ticket -- c1 '$(touch planted); id' working
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 10 exec --raw -- drush php:script scripts/e2e/playground-ticket.php -- c1 $(touch planted); id working' ] || fail "calls: $(cat "$TRACE")"
[ ! -e "$provision_tree/planted" ] || fail 'an argument ran through a shell'
dispatch exec designbook -- save 0123456789abcdef/fedcba9876543210 sec--scene default desktop-frame.mjs
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 19 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash .bakers/scripts/designbook-cli.sh reference save --reference /var/www/html/web/themes/custom/bb_theme/designbook/references/0123456789abcdef/fedcba9876543210 --url http://localhost:6006/iframe.html?id=sec--scene&viewMode=story --state default --session anonymous --prelude /var/www/html/web/themes/custom/bb_theme/designbook/preludes/desktop-frame.mjs' ] || fail "calls: $(cat "$TRACE")"
dispatch exec designbook -- capture-image 0123456789abcdef/fedcba9876543210 sec--scene desktop members default 1440 none 'body > div:nth-of-type(5) > div'
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 25 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash .bakers/scripts/designbook-cli.sh reference capture-image --reference /var/www/html/web/themes/custom/bb_theme/designbook/references/0123456789abcdef/fedcba9876543210 --path desktop--members--default.png --url http://localhost:6006/iframe.html?id=sec--scene&viewMode=story --width 1440 --view desktop --state default --selector body > div:nth-of-type(5) > div --session anonymous' ] || fail "calls: $(cat "$TRACE")"
# Any other CLI command passes through unchanged: flags without `=value`, theme-relative values.
designbook_cli='ddev-own-project.sh;ddev %s exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash .bakers/scripts/designbook-cli.sh %s'
while IFS='|' read -r count args; do
  # shellcheck disable=SC2086
  dispatch exec designbook -- $args
  [ "$rc" = 0 ] || fail "exit $rc: $args: $out"
  # shellcheck disable=SC2059
  [ "$(paste -sd ';' "$TRACE")" = "$(printf "$designbook_cli" "$count" "$args")" ] || fail "calls: $(cat "$TRACE")"
done <<'EOF'
10|intake design-entity --palette
16|plan build design-entity --tasks designbook/workflows/t/tasks.json --name groups-row --format json
14|plan done designbook/plans/x/plan.md --task map --data-file designbook/workflows/t/r.json
10|validate entity-mapping group
16|compare-images --reference a.png --actual b.png --diff designbook/verify-diffs/d.png --threshold 0.1
EOF
dispatch exec designbook -- build
[ "$rc" = 0 ] || fail "build: exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 8 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash -c cd web/themes/custom/bb_theme && npx storybook build --output-dir storybook-static' ] || fail "calls: $(cat "$TRACE")"
# A Drupal target is a path on this container's site, observed as a signed-in persona.
dispatch exec designbook -- capture-image 0123456789abcdef/fedcba9876543210 north-lead@/bakers/project/bb/tickets desktop row default 1280 none '[data-table-row]'
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 25 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash .bakers/scripts/designbook-cli.sh reference capture-image --reference /var/www/html/web/themes/custom/bb_theme/designbook/references/0123456789abcdef/fedcba9876543210 --path desktop--row--default.png --url http://localhost/bakers/project/bb/tickets --width 1280 --view desktop --state default --selector [data-table-row] --session north-lead' ] || fail "calls: $(cat "$TRACE")"
dispatch exec designbook -- session north-lead
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 10 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash -c cd web/themes/custom/bb_theme && node /var/www/html/.bakers/scripts/designbook-session.mjs "$(drush uli --name "$1" --uri http://localhost --no-browser)" "designbook/sessions/$1.json" session north-lead' ] || fail "calls: $(cat "$TRACE")"
# Reference commands take a revision and read JSON flags from a file; `to` keeps long output in a file.
dispatch exec designbook -- to need.json reference approval-check --reference 0123456789abcdef/fedcba9876543210 --need designbook/plans/x/need.json
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 14 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright OUT=designbook/out/need.json bash .bakers/scripts/designbook-cli.sh reference approval-check --reference /var/www/html/web/themes/custom/bb_theme/designbook/references/0123456789abcdef/fedcba9876543210 --need @json:designbook/plans/x/need.json' ] || fail "calls: $(cat "$TRACE")"
# The CLI reads --capture and --contract from the file, so those paths pass through unchanged.
dispatch exec designbook -- reference publish --capture designbook/out/cap.json --workflow-id extract-reference --owner designbook/plans/x/plan.md --contract designbook/out/contract.json
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 17 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash .bakers/scripts/designbook-cli.sh reference publish --capture designbook/out/cap.json --workflow-id extract-reference --owner /var/www/html/web/themes/custom/bb_theme/designbook/plans/x/plan.md --contract designbook/out/contract.json' ] || fail "calls: $(cat "$TRACE")"
# Figma evidence enters through `reference import` and `--input`, files the run wrote into the theme.
dispatch exec designbook -- reference import --reference 0123456789abcdef/fedcba9876543210 --input designbook/out/doc.json --contract designbook/out/contract.json
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 15 exec --raw -- env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash .bakers/scripts/designbook-cli.sh reference import --reference /var/www/html/web/themes/custom/bb_theme/designbook/references/0123456789abcdef/fedcba9876543210 --input designbook/out/doc.json --contract designbook/out/contract.json' ] || fail "calls: $(cat "$TRACE")"
for args in 'intake --config=x' 'intake x --config-dir y' 'plan build w --output /x' 'plan done ../../p --task t --data-file r' 'intake @x' 'reference import --input /etc/passwd' 'build x' 'compare-images --reference -x'; do
  # shellcheck disable=SC2086
  dispatch exec designbook -- $args
  [ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail "invalid designbook exec ran actions: $args: $out"
done
for args in 'save ../../x/fedcba9876543210 s d none' 'save 0123456789abcdef/fedcba9876543210 s d ../x.mjs' 'save 0123456789abcdef/fedcba9876543210 s --state=x none' 'capture-image 0123456789abcdef/fedcba9876543210 s v x d wide none' 'capture-image 0123456789abcdef/fedcba9876543210 s v x d 1440 none --selector=x' 'capture-image 0123456789abcdef/fedcba9876543210 s v x d 1440 none a;id' 'check' 'start x' 'save 0123456789abcdef/fedcba9876543210 north-lead@/a/../x d none' 'save 0123456789abcdef/fedcba9876543210 north-lead@http://x d none' 'session anonymous' 'session -x' 'reference image --reference ../x --path a.png' 'reference inspect --config x' 'reference approval-check --need {} ' 'reference approval-check --need designbook/n.yml' 'to ../x.json intake a' 'to x.json'; do
  # shellcheck disable=SC2086
  dispatch exec designbook -- $args
  [ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail "invalid designbook exec ran actions: $args: $out"
done
for args in 'exec' 'exec web -- drush uli' 'exec other' 'exec phpcs -- x' 'exec phpcs x' 'exec uli' 'exec uli -- --name=admin' 'exec uli -- a;id' 'exec playwright -- --config=/x' 'exec playground-ticket -- c1 --eval' 'exec phpunit' 'exec phpunit -- --filter=X' 'exec phpunit-mariadb -- a;id' 'exec paratest' 'exec paratest -- a b' 'exec paratest -- --processes=99' 'exec down -- x'; do
  # shellcheck disable=SC2086
  dispatch $args
  [ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail "invalid exec ran actions: $args: $out"
done

# hooks.links keys: a fixed command each, its args only as checked BAKERS_LINK_* variables; the URL
# is printed last, a stopped site started first.
case=provision-link
links="$(cd "$root" && node --input-type=module -e 'const l = (await import("./.bakers/project.config.js")).default.hooks.links; for (const [k, v] of Object.entries(l)) console.log(`${k}|${v.command}`)')"
[ "$links" = "$(printf '%s\n' 'login|bash .bakers/provision.sh link login' 'preview|bash .bakers/provision.sh link preview' 'docs|bash .bakers/provision.sh link docs')" ] || fail "unstable entry points: $links"
BAKERS_LINK_USER=north-lead BAKERS_LINK_PATH=/bakers/tickets dispatch link login
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 2 describe -j;ddev-own-project.sh;ddev 10 exec --raw -- drush uli --name north-lead --uri https://x.ddev.site /bakers/tickets' ] || fail "calls: $(cat "$TRACE")"
touch "$TRACE.stopped"; BAKERS_LINK_USER=north-lead BAKERS_LINK_PATH= dispatch link login
[ "$rc" = 0 ] || fail "stopped: exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 2 describe -j;ddev 1 start;ddev 2 describe -j;ddev-own-project.sh;ddev 9 exec --raw -- drush uli --name north-lead --uri https://x.ddev.site' ] || fail "stopped: calls: $(cat "$TRACE")"
dispatch link preview
[ "$rc" = 0 ] && [ "$out" = https://x.ddev.site ] || fail "preview: exit $rc: $out"
dispatch link docs
[ "$rc" = 0 ] && [ "$(paste -sd ';' "$TRACE")" = 'docs-preview.sh url' ] || fail "docs: exit $rc: $(cat "$TRACE")"
# No running preview: build one, then print its URL; a failed build fails the link.
FAIL_COMMAND=docs-preview.sh dispatch link docs
[ "$rc" != 0 ] && [ "$(paste -sd ';' "$TRACE")" = 'docs-preview.sh url;worktree-deps.sh --all;docs-preview.sh' ] || fail "docs fallback: exit $rc: $(cat "$TRACE")"
for env in 'BAKERS_LINK_USER=' 'BAKERS_LINK_USER=--uid=1' 'BAKERS_LINK_USER=a;id' 'BAKERS_LINK_PATH=x BAKERS_LINK_USER=north-lead' 'BAKERS_LINK_PATH=-x BAKERS_LINK_USER=north-lead'; do
  # shellcheck disable=SC2086
  env $env bash -c ': > "$TRACE"; cd "$1" && PATH="$1/bin:$PATH" bash .bakers/provision.sh link login' link "$provision_tree" >/dev/null 2>&1 && fail "invalid link ran: $env"
  [ ! -s "$TRACE" ] || fail "invalid link ran actions: $env: $(cat "$TRACE")"
done
for args in 'link' 'link other' 'link login x'; do
  # shellcheck disable=SC2086
  dispatch $args
  [ "$rc" != 0 ] && [ ! -s "$TRACE" ] || fail "invalid link ran actions: $args: $out"
done

# `down` stops this worktree's site on the host and drops the reuse marker, also when stop fails.
case='provision-exec down'
down_marker="$provision_tree/.ddev/.bakers-test/profile"
mkdir -p "$(dirname "$down_marker")"; echo recipe-test > "$down_marker"
dispatch exec down
[ "$rc" = 0 ] || fail "exit $rc: $out"
[ "$(paste -sd ';' "$TRACE")" = 'ddev-own-project.sh;ddev 1 stop' ] || fail "calls: $(cat "$TRACE")"
[ ! -e "$down_marker" ] || fail 'marker left'
dispatch exec down
[ "$rc" = 0 ] || fail "repeat: exit $rc: $out"
case=down-ddev-fails; echo recipe-test > "$down_marker"
export FAIL_COMMAND=ddev; dispatch exec down; unset FAIL_COMMAND
[ "$rc" != 0 ] || fail 'exit 0'
grep -q 'ddev broke' <<<"$out" || fail "output lost: $out"
[ ! -e "$down_marker" ] || fail 'marker left'
case=down-parent-project; echo recipe-test > "$down_marker"
export FAIL_COMMAND=ddev-own-project.sh; dispatch exec down; unset FAIL_COMMAND
[ "$rc" != 0 ] && [ -e "$down_marker" ] && ! grep -q '^ddev ' "$TRACE" || fail "touched the parent's site: $(cat "$TRACE")"

# A reused site whose database is behind the code: `down`, then provision_up installs afresh.
case=down-then-up; arrange running recipe-test 200
mkdir -p "$work/app/.bakers/scripts"; cp "$root/.bakers/provision.sh" "$work/app/.bakers/"
printf '#!/bin/bash\n' > "$work/app/.bakers/scripts/ddev-own-project.sh"
rc=0; out="$(cd "$work/app" && PATH="$work/bin:$PATH" bash .bakers/provision.sh exec down 2>&1)" || rc=$?
[ "$rc" = 0 ] || fail "down: exit $rc: $out"
run recipe-test
[ "$rc" = 0 ] || fail "exit $rc: $out"
grep -qx 'init --provider recipe-test' "$STATE/calls" || fail "reused, no init: $(cat "$STATE/calls")"
grep -qF "installed $URL" <<<"$out" || fail "no installed URL: $out"

# Under an isolating runtime the host installs nothing: the run could have rewritten package.json.
case=isolated-deps
deps_tree="$work/deps"
mkdir -p "$deps_tree/bakers-cli" "$deps_tree/bin"
touch "$deps_tree/bakers-cli/pnpm-lock.yaml" "$deps_tree/bakers-cli/package.json"
printf '#!/bin/bash\necho "pnpm $*" >> "$TRACE"\n' > "$deps_tree/bin/pnpm"; chmod +x "$deps_tree/bin/pnpm"
: > "$TRACE"; rc=0
(cd "$deps_tree" && BAKERS_RUNTIME_ISOLATES=1 PATH="$deps_tree/bin:$PATH" bash "$root/.bakers/scripts/worktree-deps.sh" --all >/dev/null 2>&1) || rc=$?
[ "$rc" = 0 ] && [ ! -s "$TRACE" ] || fail "installed on the host: exit $rc: $(cat "$TRACE")"
(cd "$deps_tree" && BAKERS_RUNTIME_ISOLATES=0 PATH="$deps_tree/bin:$PATH" bash "$root/.bakers/scripts/worktree-deps.sh" >/dev/null 2>&1) || rc=$?
grep -q '^pnpm install' "$TRACE" || fail 'runtime-host no longer installs'

# An isolated run's workspace has no Git: the own-project check takes the worktree from the conductor.
case=own-project-without-git
plain="$work/plain"; mkdir -p "$plain"
arrange running - 200; export APPROOT="$plain"; rc=0
out="$(cd "$plain" && GIT_CEILING_DIRECTORIES="$work" BAKERS_RUNTIME_ISOLATES=1 BAKERS_WORKTREE_PATH="$plain" PATH="$work/bin:$PATH" bash "$root/.bakers/scripts/ddev-own-project.sh" 2>&1)" || rc=$?
[ "$rc" = 0 ] || fail "exit $rc: $out"

# The site containers are as untrusted as a run: what the host executes or reads is read-only there.
case=compose-protection
protection="$root/.ddev/docker-compose.protection.yaml"
for mount in '../.bakers:/var/www/html/.bakers:ro' '../.github:/var/www/html/.github:ro' '.:/var/www/html/.ddev:ro' '../.git:/var/www/html/.git:ro'; do
  grep -qF -- "- $mount" "$protection" || fail "missing read-only mount $mount"
done
node --input-type=module -e '
const { runtime } = (await import(process.argv[1])).default;
const want = { docker: [".ddev", ".github"], bwrap: [".ddev", ".github"], microsandbox: [".ddev", ".github"], sbx: [".github"] };
if ("read_only" in runtime) process.exit(1);
for (const [alias, paths] of Object.entries(want))
  if (JSON.stringify(runtime[alias]?.locked) !== JSON.stringify(paths)) process.exit(1);
' "$root/.bakers/project.config.js" || fail 'project.config.js does not lock .ddev and .github for docker, bwrap and microsandbox and .github for sbx, or still sets runtime.read_only'
for path in .ddev/config.worktree.yaml .ddev/.gitignore; do
  git -C "$root" check-ignore -q "$path" || fail "host-written $path is not ignored"
done
[ -z "$(git -C "$root" ls-files .ddev/.gitignore .ddev/config.worktree.yaml)" ] || fail 'a host-written DDEV file is tracked'

# Agents run Playwright through provision_exec, so the web image's browsers must match the suite's lock.
case=playwright-image
locked="$(node -p 'require(process.argv[1]).packages["node_modules/@playwright/test"].version' "$root/tests/playwright/package-lock.json")"
image="$root/.ddev/web-build/Dockerfile.playwright"
grep -qF "playwright@$locked " "$image" 2>/dev/null || fail "$image does not install playwright@$locked"
grep -qE '@playwright/cli@[0-9]+\.[0-9]+\.[0-9]+ ' "$image" 2>/dev/null || fail "$image does not pin @playwright/cli"
grep -qF "cd tests/playwright && npm ci" "$root/.ddev/commands/host/init" || fail 'init does not install the Playwright suite'

# Install output and seeded fixture files must remain writable with .ddev mounted read-only.
case=container-artifacts
artifact_root="$work/artifacts-project"
mkdir -p "$artifact_root/.ddev" "$work/install-bin"
printf '#!/bin/bash\necho install-output\n' > "$work/install-bin/drush"
printf '#!/bin/bash\nexit 0\n' > "$work/install-bin/sudo"
printf '#!/bin/bash\necho seed-output\nexit 23\n' > "$work/seed.sh"
chmod +x "$work/install-bin/"*
sed "s@/var/www/html@$artifact_root@g" "$root/.ddev/providers/recipe-install.sh" > "$work/recipe-install.sh"
rc=0
out="$(PATH="$work/install-bin:$PATH" bash "$work/recipe-install.sh" recipe-test "$work/seed.sh" 2>&1)" || rc=$?
[ "$rc" = 23 ] || fail "seed failure lost: exit $rc: $out"
grep -q seed-output <<<"$out" || fail "seed output lost: $out"
[ -f "$artifact_root/tests/artifacts/bakers/init-recipe-test.log" ] || fail 'install log is outside writable artifacts directory'
[ ! -d "$artifact_root/.ddev/.bakers-test" ] || fail 'container install wrote into .ddev'
grep -qxF '/tests/artifacts/bakers/' "$root/.gitignore" || fail 'runtime artifacts are not gitignored'
grep -qxF 'tests/artifacts/bakers/' "$root/.dockerignore" || fail 'runtime artifacts enter Docker build contexts'
for entry in .ddev/commands/web/bakers-init-test .ddev/commands/web/bakers-test-integration .ddev/providers/existing-config.yaml bakers-cli/vitest.config.integration.ts scripts/ci/github-image-gate.sh; do
  grep -qF 'tests/artifacts/bakers' "$root/$entry" || fail "$entry does not use writable runtime artifacts"
done

# That test code is untrusted: the web container gets no SSH agent and no registry token.
case=container-credentials
config="$root/.ddev/config.yaml"
grep -qE '^omit_containers: \[.*ddev-ssh-agent.*\]' "$config" || fail 'ddev-ssh-agent is not omitted'
for token in KEYTEC_REGISTRY_TOKEN KEYTEC_REGISTRY_WRITE_TOKEN; do
  grep -qE "^  - $token=\$" "$config" || fail "$token is not blanked in web_environment"
done

[ "$failures" = 0 ] || exit 1
echo 'PASS ddev provision: ready, stopped, missing, other profile, init failure, URL 500, no provider, parent project, registration, provision dispatch, provision exec, down, down then up, links, isolated deps, own project without Git, Compose protection, Playwright image, writable artifacts, container credentials'
