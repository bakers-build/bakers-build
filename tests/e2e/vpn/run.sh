#!/usr/bin/env bash
# The private network end to end, on this worktree's running recipe-test site and its Headscale:
# north-lead reaches north-bot-runner over SSH, south-lead does not, and access ends within 60 s.
#   bash tests/e2e/vpn/run.sh
# Needs a built bakers-cli (`pnpm -r run build`) and tailscale and tailscaled on this host, whose
# binaries the test nodes run in containers; the host's own Tailscale is never touched.
# Restores the site and the network when it ends. Takes about two minutes: the sync's real 30 s cadence.
set -euo pipefail
cd "$(dirname "$0")/../../.."
bash .bakers/scripts/ddev-own-project.sh
site=$(ddev exec printenv DDEV_SITENAME)
web=ddev-$site-web
hs() { docker exec "ddev-$site-headscale" headscale "$@"; }
domain=vpn.$site.ddev.site
image=$(docker inspect -f '{{.Config.Image}}' "$web")
state=tests/artifacts/bakers/vpn
visibility=/var/www/html/$state/machine-visibility.json
ca=/mnt/ddev-global-cache/mkcert/rootCA.pem
machine=north-bot-runner
prefix=vpn-e2e-$site

[ "$(hs nodes list -o json | jq 'length')" = 0 ] || { echo 'The local Headscale already has nodes; remove them first.' >&2; exit 1; }
rm -rf "$state"; mkdir -p "$state"
work=$(mktemp -d)

world() { docker exec -u "$(id -u)" -w /var/www/html "$web" vendor/bin/drush php:script tests/e2e/vpn/world.php -- "$1" "$visibility"; }
cleanup() {
  local rc=$?
  set +e
  [ "$rc" = 0 ] || tail -n 20 "$work"/*.log >&2
  docker ps -aq --filter "name=^$prefix-" | xargs -r docker rm -f >/dev/null
  world restore
  hs nodes list -o json | jq -r '.[].id' | while read -r id; do hs nodes delete "$id" --force; done
  hs users list -o json | jq -r '.[].id' | while read -r id; do hs users delete "$id" --force; done
  [ -z "${client_id:-}" ] || hs api oauth-clients delete "$client_id" --force
  [ -z "${key_id:-}" ] || hs api keys delete "$key_id" --force
  docker exec "ddev-$site-headscale" headscale policy set --force /etc/headscale/seed-policy.json
  rm -rf "$state" "$work"
  exit "$rc"
} >/dev/null
trap cleanup EXIT

fail() { echo "FAIL $*" >&2; exit 1; }
pass() { echo "PASS $*"; }
# container <name> <docker option>… -- <command>…: one test container, as root, beside the site.
container() {
  local name=$1 options=(); shift
  while [ "$1" != -- ]; do options+=("$1"); shift; done; shift
  docker run -d --name "$prefix-$name" --hostname "$name" --network ddev_default --user root --entrypoint "$1" \
    -v ddev-global-cache:/mnt/ddev-global-cache:ro -v "$PWD:/var/www/html:ro" -w /var/www/html \
    -e SSL_CERT_FILE=$ca -e NODE_EXTRA_CA_CERTS=$ca "${options[@]}" "$image" "${@:2}" >/dev/null
}
node_() {
  container "$1" -v "$(command -v tailscale):/usr/bin/tailscale:ro" -v "$(command -v tailscaled || echo /usr/sbin/tailscaled):/usr/sbin/tailscaled:ro" \
    -- tailscaled --tun=userspace-networking --statedir=/var/lib/tailscale
  wait_for 15 on "$1" test -S /var/run/tailscale/tailscaled.sock || fail "$1: tailscaled does not start"
}
on() { docker exec "$prefix-$1" "${@:2}"; }
# wait_for <seconds> <command>…
wait_for() { local end=$((SECONDS + $1)); shift; until "$@" >/dev/null 2>&1; do [ $SECONDS -lt $end ] || return 1; sleep 1; done; }
# login <node> <persona> [<tailscale up option>…]: `tailscale up`, then the bakers login in a browser.
login() {
  local name=$1 persona=$2 url uli; shift 2
  (on "$name" tailscale up --login-server "https://$domain" --hostname "$name" "$@" >"$work/up-$name.log" 2>&1 || true) &
  wait_for 20 grep -q /register/ "$work/up-$name.log" || fail "$name: no login URL"
  url=$(grep -o "https://[^ ]*/register/[^ ]*" "$work/up-$name.log" | head -n 1)
  uli=$(ddev drush uli --name "$persona" --uri "https://$site.ddev.site" --no-browser)
  docker exec -w /var/www/html "ddev-$site-playwright" node tests/e2e/vpn/login.mjs "$uli" "$url" >"$work/login-$name.log" 2>&1
}
nodes() { hs nodes list -o json; }
ssh_() { on "$1" timeout 8 tailscale ssh "$2@bb-$machine" true 2>/dev/null; }
port80() { on "$1" bash -c "timeout 5 tailscale nc bb-$machine 80 < <(printf 'GET / HTTP/1.0\r\n\r\n'; sleep 2) | grep -q reached"; }
synced() { docker logs "$prefix-sync" 2>&1; }
logged() { synced | grep -q "$1"; }

# --- AC2: the runner joins by itself, through the runner's own join code.
world setup
secret=$(hs api oauth-clients create auth_keys --tags tag:bb-machine -d vpn-e2e 2>"$work/client.log")
client_id=$(hs api oauth-clients list -o json | jq -r '.[] | select(.description == "vpn-e2e") | .id')
api_key=$(hs api keys create --expiry 1h 2>"$work/key.log")
key_id=$(sed -n 's/^API key \([0-9]*\) .*/\1/p' "$work/key.log")
node_ runner & node_ north & node_ south & node_ claimer & wait
on runner useradd --create-home bakers
on runner bash -c "node -e 'require(\"http\").createServer((q, r) => r.end(\"reached\")).listen(80)' >/dev/null 2>&1 &"
docker exec -e BAKERS_VPN_CLIENT_SECRET="$secret" "$prefix-runner" node --input-type=module -e "
import { joinVpn } from '/var/www/html/bakers-cli/addons/tailscale/dist/src/vpn.js';
const log = (_, text) => console.log(text);
await joinVpn({ vpn: { session: async () => ({ login_server: 'https://$domain' }) }, machineId: '$machine', logger: { info: log, warn: log } }, 'bakers');
" >"$work/join.log" 2>&1
nodes | jq -e --arg host "bb-$machine" 'length == 1 and .[0].name == $host and .[0].owner.tags == ["tag:bb-machine"]' >/dev/null || fail "AC2 runner join"
pass "AC2 the runner joined as bb-$machine with tag:bb-machine"

# --- AC1: people sign in with bakers; AC2: a person cannot take the machine tag.
login north north-lead & north=$!
login south south-lead & south=$!
login claimer north-lead --advertise-tags=tag:bb-machine & claimer=$!
wait $north || fail "north login"; wait $south || fail "south login"; wait $claimer || true
wait_for 20 on north tailscale status --peers=false || fail "AC1 north is not connected"
wait_for 20 on south tailscale status --peers=false || fail "AC1 south is not connected"
for persona in north south; do
  nodes | jq -e --arg host $persona --arg mail "$persona-lead@example.test" 'any(.[]; .name == $host and .owner.user.email == $mail)' >/dev/null || fail "AC1 $persona"
  grep -q "pkce=S256 redirect=https://$domain/oidc/callback" "$work/login-$persona.log" || fail "AC1 $persona: PKCE or redirect"
done
pass "AC1 both devices belong to their bakers accounts (PKCE S256, exact redirect)"
nodes | jq -e 'length == 3' >/dev/null || fail "AC2 a person's device joined with the machine tag"
grep -qi 'not permitted' "$work/login-claimer.log" "$work/up-claimer.log" || fail "AC2 the tag claim was not refused by name"
pass "AC2 a person's claim of tag:bb-machine is refused, no node"

# --- AC3, AC5: before any policy nobody gets in; then only who sees the machine, only port 22, only as bakers.
if ssh_ north bakers; then fail "AC3 reach without a policy"; fi
container sync -e VISIBILITY_FILE=$visibility -e VPN_API_URL="https://$domain" -e VPN_API_KEY="$api_key" -e VPN_DOMAIN="$domain" \
  -- node bakers-cli/addons/tailnet-sync/dist/src/main.js
wait_for 15 logged grant_added || fail "the sync wrote no grant"
wait_for 20 ssh_ north bakers || fail "AC5 north-lead cannot ssh"
pass "AC3 AC5 north-lead: ssh bakers@bb-$machine, no key"
on runner bash -c '! ls /home/bakers/.ssh/authorized_keys /home/bakers/.ssh/id_* 2>/dev/null' || fail "AC7 a key exists on the machine"
if ssh_ north root; then fail "AC3 ssh as root"; fi
on runner curl -s localhost | grep -q reached || fail "port 80 has no listener, the next check would prove nothing"
if port80 north; then fail "AC3 port 80 is open to north-lead"; fi
if ssh_ south bakers || port80 south; then fail "AC3 south-lead reaches the machine"; fi
pass "AC3 no root, no port 80, nothing for south-lead"

# --- AC4: a failed sync changes nothing.
before=$(hs policy get)
mv "$state/machine-visibility.json" "$state/away"
wait_for 45 logged 'sync skipped, policy unchanged' || fail "AC4 the failed sync is not logged"
[ "$(hs policy get)" = "$before" ] || fail "AC4 a failed sync changed the policy"
ssh_ south bakers && fail "AC4 a failed sync added access"
pass "AC4 a failed sync is logged and leaves the policy"

# --- AC4: leaving the team ends access within 60 s; the hook writes the file again.
start=$SECONDS
world leave
gone() { ! ssh_ north bakers; }
wait_for 60 gone || fail "AC4 north-lead still gets in after 60 s"
took=$((SECONDS - start))
[ $took -lt 60 ] || fail "AC4 revocation took $took s"
wait_for 5 logged grant_removed || fail "AC7 the removal is not logged"
pass "AC4 leaving the team ended access after $took s"

# --- AC4: a blocked account loses its device.
world block
wait_for 60 bash -c "! docker exec ddev-$site-headscale headscale nodes list -o json | grep -q north-lead@" || fail "AC4 the blocked account keeps its device"
nodes | jq -e 'length == 2' >/dev/null || fail "AC4 more than the blocked account's device is gone"
pass "AC4 the blocked account's device is deleted, the others stay"

# --- AC7: who got which machine when.
for event in grant_added grant_removed; do
  synced | grep "\"event\":\"$event\",\"account\":\"north-lead@example.test\",\"machine\":\"$machine\",\"time\":\"20" || fail "AC7 $event"
done
logged south-lead@ && fail "AC7 a grant for south-lead"
pass "AC7 the change log names account, machine and time"
