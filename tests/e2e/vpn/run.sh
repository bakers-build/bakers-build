#!/usr/bin/env bash
# The private network end to end, on this worktree's running recipe-test site and its Headscale:
# north-lead reaches north-bot-runner over SSH, south-lead does not, and access ends within 60 s.
# Then the same with a workspace's own Headscale, which only the sync in `bakers daemon` connects to bakers.
#   bash tests/e2e/vpn/run.sh [site|own]    one half only
# Needs a built bakers-cli (`pnpm -r run build`) and tailscale and tailscaled on this host, whose
# binaries the test nodes run in containers; the host's own Tailscale is never touched.
# Restores the site and the network when it ends. Takes about five minutes: the syncs' real cadence.
set -euo pipefail
cd "$(dirname "$0")/../../.."
half=${1:-all}
bash .bakers/scripts/ddev-own-project.sh
site=$(ddev exec printenv DDEV_SITENAME)
web=ddev-$site-web
headscale=ddev-$site-headscale
hs() { docker exec "$headscale" headscale "$@"; }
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

world() { docker exec -u "$(id -u)" -w /var/www/html "$web" vendor/bin/drush php:script tests/e2e/vpn/world.php -- "$1" "$visibility" "${@:2}"; }
cleanup() {
  local rc=$?
  set +e
  headscale=ddev-$site-headscale
  [ "$rc" = 0 ] || { synced >"$work/sync.log"; tail -n 20 "$work"/*.log >&2; }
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
# bakers_up=1: through `bakers tailscale up`, which reads the address with the connection's account.
login() {
  local name=$1 persona=$2 url uli command; shift 2
  command=(tailscale up --login-server "https://$domain" --hostname "$name" "$@")
  [ -z "${bakers_up:-}" ] || command=(bash -c "$sign_in && $join_network")
  (on "$name" "${command[@]}" >"$work/up-$name.log" 2>&1 || true) &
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

site_network() {
# --- AC2: the runner joins by itself, through the runner's own join code.
world setup
secret=$(hs api oauth-clients create auth_keys --tags tag:bb-machine -d vpn-e2e 2>"$work/client.log")
client_id=$(hs api oauth-clients list -o json | jq -r '.[] | select(.description == "vpn-e2e") | .id')
api_key=$(hs api keys create --expiry 1h 2>"$work/key.log")
key_id=$(sed -n 's/^API key \([0-9]*\) .*/\1/p' "$work/key.log")
node_ runner & node_ north & node_ south & node_ claimer & wait
on runner useradd --create-home bakers
on runner bash -c "node -e 'require(\"http\").createServer((q, r) => r.end(\"reached\")).listen(80)' >/dev/null 2>&1 &"
docker exec -e CLIENT_SECRET="$secret" "$prefix-runner" node --input-type=module -e "
import { joinVpn } from '/var/www/html/bakers-cli/addons/tailscale/dist/src/vpn.js';
const log = (_, text) => console.log(text);
await joinVpn({ vpn: { session: async () => ({ login_server: 'https://$domain' }) }, machineId: '$machine', logger: { info: log, warn: log } }, 'bakers', process.env.CLIENT_SECRET);
" >"$work/join.log" 2>&1
nodes | jq -e --arg host "bb-$machine" 'length == 1 and .[0].name == $host and .[0].owner.tags == ["tag:bb-machine"]' >/dev/null || fail "AC2 runner join"
pass "AC2 the runner joined as bb-$machine with tag:bb-machine"

# --- AC1: people sign in with bakers; AC2: a person cannot take the machine tag.
login north north-lead & north=$!
login south south-lead & south=$!
wait $north || fail "north login"; wait $south || fail "south login"
# After north: a sign-in voids the same account's other one-time login links.
login claimer north-lead --advertise-tags=tag:bb-machine || true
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
  -- node bakers-cli/addons/tailscale/dist/src/main.js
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

# --- AC4: a blocked account loses its device, although its e-mail changed since it signed in.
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
world restore
}

# A Headscale of the workspace's own: bakers gives it a sign-in client and knows nothing else of it.
own_network() {
domain=own-vpn.$site.ddev.site
headscale=$prefix-own-headscale
own=$(world own "https://$domain")
of() { jq -r ".$1" <<<"$own"; }
docker exec -w "/var/www/html/$state" "$web" mkcert -cert-file own.pem -key-file own-key.pem "$domain" 2>/dev/null
docker exec "$web" chmod 644 "/var/www/html/$state/own-key.pem"
docker cp "ddev-$site-headscale:/etc/headscale/config.yaml" - | tar -xO | sed \
  -e "s|^server_url:.*|server_url: https://$domain|" -e 's|^listen_addr:.*|listen_addr: 0.0.0.0:443|' \
  -e "s|client_id: .*|client_id: $(of login_id)|" \
  -e '$a tls: {cert_path: /state/own.pem, key_path: /state/own-key.pem}' >"$state/own.yaml"
docker run -d --name "$headscale" --network ddev_default --network-alias "$domain" --user root --tmpfs /var/lib/headscale \
  -v ddev-global-cache:/mnt/ddev-global-cache:ro -v "$PWD/$state:/state:ro" -v "$PWD/$state/own.yaml:/etc/headscale/config.yaml:ro" \
  -e SSL_CERT_FILE=$ca -e HEADSCALE_OIDC_CLIENT_SECRET="$(of login_secret)" \
  "$(docker inspect -f '{{.Config.Image}}' "ddev-$site-headscale")" serve >/dev/null
wait_for 20 hs users list || { docker logs --tail 5 "$headscale" >&2; fail "the workspace's Headscale does not start"; }
own_key=$(hs api keys create --expiry 1h 2>/dev/null | tail -n 1)
cat >"$state/connection.config.js" <<JS
// @bakers-schema-version 1
export default {
  schema_version: 1,
  site: { base_url: 'https://$site.ddev.site', jsonapi_prefix: '/jsonapi' },
  plugins: [
    { plugin: '@bakers-build/addon-essentials' },
    { plugin: '@dropsh/plugin-oauth2', export: 'oauth2Plugin', with: {
      id: 'bakers', default: true, type: 'oauth2_client_credentials', scope: 'bb:session',
      client_id: '$(of key_id)', client_secret: '$(of key_secret)', token_url: 'https://$site.ddev.site/oauth/token',
    } },
  ],
};
JS
chmod 600 "$state/connection.config.js"
connection=/var/www/html/$state/connection.config.js
sign_in="node bakers-cli/bin/bakers auth login --config '$connection' --provider bakers"
join_network="node bakers-cli/bin/bakers tailscale up --config '$connection'"
node_ box & node_ lead & node_ mate & node_ stranger & wait
on box useradd --create-home bakers

# --- Members of any rank sign in; an account of another workspace does not.
bakers_up=1 login lead north-lead & lead=$!
login mate north-contributor & mate=$!
login stranger south-lead & stranger=$!
wait $lead || fail "own: north-lead login"; wait $mate || fail "own: north-contributor login"; wait $stranger || true
wait_for 20 on lead tailscale status --peers=false || fail "own: north-lead is not connected"
wait_for 20 on mate tailscale status --peers=false || fail "own: north-contributor is not connected"
nodes | jq -e '[.[].name] | sort == ["lead", "mate"]' >/dev/null || fail "own: not exactly the two members' devices"
pass "own: members sign in, an account of another workspace gets no device"
wait_for 10 grep -q "^Connected to https://$domain" "$work/up-lead.log" || fail "own: bakers tailscale up does not report the join"
on lead bash -c "$join_network" >"$work/up-again.log" 2>&1 || fail "own: bakers tailscale up fails on a connected computer"
grep -q "already connected to https://$domain" "$work/up-again.log" || fail "own: bakers tailscale up does not see the connection"
pass "own: north-lead joined through bakers tailscale up, a second one changes nothing"

# --- The machine asks through its runner; the sync admits it. No key on either side.
join() {
  docker exec -i "$prefix-box" node --input-type=module - >"$work/own-join.log" 2>&1 <<JS
import { createBbConnectionClient, loadBbConfig } from '/var/www/html/bakers-cli/core/dist/src/index.js';
import { DrupalBbRemote } from '/var/www/html/bakers-cli/addons/remote-drupal/dist/src/index.js';
import { checkVpn, joinVpn } from '/var/www/html/bakers-cli/addons/tailscale/dist/src/vpn.js';
const connection = await loadBbConfig({ resolveBases: ['/var/www/html/bakers-cli/host/'] }, { explicit: '$connection' });
const remote = new DrupalBbRemote(await createBbConnectionClient(connection));
const log = (_, text) => console.log(text);
const context = {
  vpn: { session: () => remote.vpnSession('vpn-e2e'), join: (id) => remote.vpnJoin('vpn-e2e', id) },
  machineId: '$machine', logger: { info: log, warn: log },
};
await joinVpn(context, 'bakers');
// The runner waits in the background; this process ends once it has joined or given up.
process.once('beforeExit', async () => log({}, (await checkVpn(context, 'bakers')).text));
JS
  grep -q "joined https://$domain as bb-$machine" "$work/own-join.log" && grep -q "vpn: ok — joined as bb-$machine" "$work/own-join.log"
}
mkdir -m 700 "$work/bakers"
(umask 077; echo "VPN_API_KEY=$own_key" >"$work/bakers/.bakers.env")
cat >"$work/bakers/machine.config.js" <<JS
export default ({ env }) => ({ schema_version: 1, machine_id: 'vpn-e2e-sync', label: 'vpn-e2e-sync', addons: [{ use: '@bakers-build/addon-tailscale', with: {
  sync: { api_key: env('VPN_API_KEY') },
} }] });
JS
container sync -v "$work/bakers:/bakers-home:ro" \
  -- bash -c "cp -r /bakers-home /root/.bakers && install -D -m 600 '$connection' /root/.bakers/connections/default.js && $sign_in && exec node bakers-cli/bin/bakers daemon run"
on box bash -c "$sign_in" >"$work/own-auth.log" 2>&1 || fail "own: the runner cannot sign in to bakers"
join || fail "own: the machine did not join"
machine_node() { nodes | jq -c --arg host "bb-$machine" '[.[] | select((.owner.tags // []) | index("tag:bb-machine"))] | if length == 1 and .[0].name == $host then .[0] else empty end'; }
machine_node | jq -e --arg tag "tag:bb-m-$(of machine_uuid)" '.owner.tags | index($tag)' >/dev/null || fail "own: no single node with the machine's tags"
pass "own: the machine joined as bb-$machine with its tags, without a client secret; runner check: vpn: ok"

# --- Only who sees the machine, only port 22.
on box bash -c "node -e 'require(\"http\").createServer((q, r) => r.end(\"reached\")).listen(80)' >/dev/null 2>&1 &"
wait_for 45 ssh_ lead bakers || fail "own: north-lead cannot ssh"
on box curl -s localhost | grep -q reached || fail "own: port 80 has no listener"
if ssh_ lead root || port80 lead; then fail "own: north-lead reaches more than ssh as bakers"; fi
if ssh_ mate bakers || port80 mate; then fail "own: a member who does not see the machine reaches it"; fi
pass "own: north-lead gets ssh as bakers only, a member who does not see the machine gets nothing"

# --- A runner that takes another name gets its own back, and access follows the machine's tag.
on box tailscale set --hostname bb-other-machine
renamed() { nodes | jq -e 'any(.[]; .name == "bb-other-machine")'; }
wait_for 10 renamed || fail "own: the machine did not take the other name"
restored() { [ -n "$(machine_node)" ]; }
wait_for 45 restored || fail "own: the machine keeps another name"
hs policy get | grep -q other-machine && fail "own: the policy names the other machine"
wait_for 45 ssh_ lead bakers || fail "own: no ssh after the name was corrected"
pass "own: a renamed machine gets its own name back and no rule under the other"

# --- Joining again replaces the machine's node.
before=$(machine_node | jq -r .id)
on box tailscale logout
join || fail "own: the machine did not join again"
wait_for 45 ssh_ lead bakers || fail "own: no ssh after joining again"
[ -n "$(machine_node)" ] || fail "own: joining again left two nodes or a wrong name"
pass "own: joining again leaves one node (was $before, is $(machine_node | jq -r .id))"

# --- The sync stays with the address it started with: another one is not used, a cleared one ends all access.
gone() { ! ssh_ lead bakers; }
world server https://elsewhere.example.org
wait_for 45 logged 'login server changed' || fail "own: the changed login server is not logged"
ssh_ lead bakers || fail "own: a changed login server ended access"
pass "own: a changed login server is logged and changes nothing"
world server
wait_for 60 gone || fail "own: north-lead still gets in after the login server was cleared"
nodes | jq -e 'length == 3' >/dev/null || fail "own: clearing the login server removed a member's device"
world server "https://$domain"
wait_for 60 ssh_ lead bakers || fail "own: no ssh after the login server was set again"
pass "own: clearing the login server ends access, setting it again restores it"

# --- Losing sight ends access within 60 s, a block removes the device.
start=$SECONDS
world leave
wait_for 60 gone || fail "own: north-lead still gets in after 60 s"
took=$((SECONDS - start)); [ $took -lt 60 ] || fail "own: revocation took $took s"
pass "own: leaving the team ended access after $took s"
world block
no_lead() { nodes | jq -e 'all(.[]; .name != "lead")'; }
wait_for 60 no_lead || fail "own: the blocked account keeps its device"
nodes | jq -e 'length == 2' >/dev/null || fail "own: more than the blocked account's device is gone"
pass "own: the blocked account's device is deleted, the others stay"

# --- Nothing secret in the logs.
synced >"$work/own-sync.log"
if grep -hE 'hskey-(authreq|api|client)' "$work/own-sync.log" "$work/own-join.log"; then fail "own: a key or login ID is logged"; fi
pass "own: no login ID or key in the logs of the sync and the runner"
}

[ "$half" = own ] || site_network
docker ps -aq --filter "name=^$prefix-" | xargs -r docker rm -f >/dev/null
[ "$half" = site ] || own_network
