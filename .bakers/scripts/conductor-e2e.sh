#!/usr/bin/env bash
# provision_up('conductor-e2e'): a playground conductor from this worktree's build, started
# detached outside the agent sandbox, so a sandboxed run can check live conductor behaviour.
#
#   conductor-e2e.sh            reset the playground, set it up, lower the version gate, start
#   conductor-e2e.sh start      start the playground conductor again, keeping the playground
#   conductor-e2e.sh stop       stop it (`bakers conductor stop`)
#   conductor-e2e.sh teardown   release conductor, playground and its sandboxes (after_done)
#
# The playground lives in the worktree (workspaces/bakers-playground), so the run reads its log and
# edits its config directly. Every ticket the conductor claims starts a paid agent run.
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd -P)"
workspace="$root/workspaces/bakers-playground"
bakers="$root/bakers-cli/bin/bakers"

# The playground is a machine of its own: its own home and machine id, nothing read from the host's
# ~/.bakers. Its commands run without the calling run's BAKERS_* environment: inherited, the run's
# BAKERS_PROJECT, BAKERS_URL and machine id named the host's real runner, which `conductor stop
# --now` then killed. Only setup keeps the caller's environment, to read the source ticket's parent.
playground_home="$root/workspaces/.bakers-playground-home"
export BAKERS_HOME="$playground_home"
playground() {
  local drop=()
  while IFS= read -r name; do [ "$name" = BAKERS_HOME ] || drop+=(-u "$name"); done < <(compgen -e | grep '^BAKERS_' || true)
  # The VM runtimes keep sandbox prefix, state and secret records under XDG_CACHE_HOME, not BAKERS_HOME.
  env "${drop[@]}" XDG_CACHE_HOME="$playground_home/cache" "$@"
}
mkdir -p "$playground_home"
# Written once, so the machine id stays stable; edit it to give playground runs a runtime or more agents.
if [ ! -f "$playground_home/machine.config.js" ]; then
  (umask 077 && cat >"$playground_home/machine.config.js" <<JS
// @bakers-schema-version 1
// The playground's own machine (.bakers/scripts/conductor-e2e.sh): runs start on the host.
export default {
  schema_version: 1,
  machine_id: '$(node -p 'crypto.randomUUID()')',
  label: 'bakers-playground',
  addons: ['@bakers-build/addon-claude'],
  agents: { routes: { default: { '*': 'opus' } } },
  permissions: { mode: 'yolo' },
  runtime: { allow_unsandboxed: true },
};
JS
  )
fi

# The sandboxes a VM runtime made for the playground: their prefix hashes the playground's own cache
# directory (sandboxPrefix in bakers-cli/addons/runtime-vm/src/sandboxes.ts), so no other runner has it.
# remove_sandboxes <cli> <addon> <argument for a JSON listing…>
remove_sandboxes() {
  local names name cli="$1" cache="$playground_home/cache/bakers/$2"
  shift 2
  command -v "$cli" >/dev/null || return 0
  names="$("$cli" ls "$@" | node -e '
    const prefix = "bb-" + require("node:crypto").createHash("sha256").update(process.argv[1]).digest("hex").slice(0, 8) + "-";
    const list = JSON.parse(require("node:fs").readFileSync(0, "utf8") || "[]") ?? [];
    for (const { name } of list) if (name.startsWith(prefix)) console.log(name);
  ' "$cache")" ||
    { echo "conductor-e2e: could not list the $cli sandboxes; the playground's may remain" >&2; return 0; }
  while IFS= read -r name; do
    [ -n "$name" ] || continue
    "$cli" rm -f "$name" </dev/null ||
      echo "conductor-e2e: could not remove a playground sandbox; run: $cli rm -f $name" >&2
  done <<<"$names"
}

teardown() {
  local status=0
  if [ -d "$workspace" ]; then
    playground bash "$root/.bakers/scripts/teardown-test-project.sh" || status=$?
  fi
  # Last: the runner has stopped, so it makes no new one.
  remove_sandboxes sbx runtime-sbx --json
  # Its VMs are in MSB_HOME; a playground that never used it has none.
  [ ! -d "$playground_home/cache/bakers/runtime-microsandbox" ] ||
    remove_sandboxes msb runtime-microsandbox --format json
  return "$status"
}

# start: `conductor start` returns once the detached conductor's first heartbeat arrived.
start() {
  local out id
  out="$(cd "$workspace" && playground "$bakers" conductor start)"
  echo "$out"
  # Only a fresh start counts: "already running" can be a record whose heartbeat outlived its process.
  id="$(sed -n 's/^started \(conductor\|runner\) \([^ ]*\) .*/\2/p' <<<"$out" | head -1)"
  [ -n "$id" ] || { echo 'conductor-e2e: conductor start reported no started conductor' >&2; exit 1; }
  cat <<EOF

Playground conductor: $id
  log      $workspace/.bakers/log.txt
  config   $workspace/.bakers/project.config.js, $workspace/.bakers/connection.config.js
  ticket   ddev(['drush', 'php:script', 'scripts/e2e/playground-ticket.php', '--', '$id', '<title>', '<state>'])
           (the ddev tool needs an sbx or microsandbox run; on a host runtime a person runs the same argv with ddev in this worktree)
  stop     provision_up('conductor-e2e-stop'); start again: provision_up('conductor-e2e-start')
EOF
}

case "${1:-}" in
  teardown) teardown; exit 0 ;;
  stop) cd "$workspace" && playground "$bakers" conductor stop; exit 0 ;;
  start) start; exit 0 ;;
  '') ;;
  *) echo "usage: $0 [start|stop|teardown]" >&2; exit 2 ;;
esac

teardown
(cd "$root/bakers-cli" && pnpm -r run build)
# setup-test-project.sh refuses any control plane whose host is not *.ddev.site before any write,
# so the gate below is lowered on this worktree's local site only. The source build reports 0.0.1.
bash "$root/.bakers/scripts/setup-test-project.sh"
(cd "$root" && ddev drush cset -y bb_core.settings min_client_version 0.0.1)
# No `conductor once` first: its fresh heartbeat makes `conductor start` report "already running" and start
# nothing. `conductor start` registers a missing conductor itself.
start
