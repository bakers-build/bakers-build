#!/usr/bin/env bash
# A workspace's own Headscale end to end, on this worktree's running recipe-test site: north-lead
# reaches north-bot-runner over SSH, others do not, and access ends within 60 s. Then Southside
# attaches to the network and is detached again. The script starts the
# Headscale (headscale.yaml); only the sync in `bakers daemon` connects it to bakers.
#   bash tests/e2e/vpn/run.sh
# Needs the `playwright` kit's browser, `npm ci` in tests/playwright, a built bakers-cli
# (`pnpm -r run build`) and tailscale and tailscaled on this host, whose
# binaries the test nodes run in containers; the host's own Tailscale is never touched.
# Restores the site and removes its containers when it ends. Takes minutes: the sync's real cadence.
set -euo pipefail
cd "$(dirname "$0")/../../.."
bash .bakers/scripts/ddev-own-project.sh
site=$(ddev exec printenv DDEV_SITENAME)
web=ddev-$site-web
hs() { docker exec "$headscale" headscale "$@"; }
domain=own-vpn.$site.ddev.site
image=$(docker inspect -f '{{.Config.Image}}' "$web")
state=tests/artifacts/bakers/vpn
ca=/var/www/html/$state/rootCA.pem
machine=north-bot-runner
prefix=vpn-e2e-$site
headscale=$prefix-own-headscale

rm -rf "$state"; mkdir -p "$state"
# From the web container: newer DDEV versions leave the shared volume without the CA.
docker exec "$web" cat /mnt/ddev-global-cache/mkcert/rootCA.pem >"$state/rootCA.pem"
work=$(mktemp -d)

world() { docker exec -u "$(id -u)" -w /var/www/html "$web" vendor/bin/drush php:script tests/e2e/vpn/world.php -- "$@"; }
cleanup() {
  local rc=$?
  set +e
  [ "$rc" = 0 ] || { synced >"$work/sync.log"; tail -n 20 "$work"/*.log >&2; }
  docker ps -aq --filter "name=^$prefix-" | xargs -r docker rm -f >/dev/null
  world restore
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
    -v "$PWD:/var/www/html:ro" -w /var/www/html \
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
# login <node> <persona>: `tailscale up`, then the bakers login in a browser.
# bakers_up=1: through `bakers tailscale up`, which reads the address with the connection's account.
login() {
  local name=$1 persona=$2 url uli command
  command=(tailscale up --login-server "https://$domain" --hostname "$name")
  [ -z "${bakers_up:-}" ] || command=(bash -c "$sign_in && $join_network")
  (on "$name" "${command[@]}" >"$work/up-$name.log" 2>&1 || true) &
  wait_for 20 grep -q /register/ "$work/up-$name.log" || fail "$name: no login URL"
  url=$(grep -o "https://[^ ]*/register/[^ ]*" "$work/up-$name.log" | head -n 1)
  uli=$(ddev drush uli --name "$persona" --uri "https://$site.ddev.site" --no-browser)
  PLAYWRIGHT_BROWSERS_PATH="${PLAYWRIGHT_BROWSERS_PATH:-/opt/playwright/browsers}" \
    node tests/e2e/vpn/login.mjs "$uli" "$url" "$headscale_ip" >"$work/login-$name.log" 2>&1
}
nodes() { hs nodes list -o json; }
ssh_() { on "$1" timeout 8 tailscale ssh "$2@bb-${3:-$machine}" true 2>/dev/null; }
port80() { on "$1" bash -c "timeout 5 tailscale nc bb-$machine 80 < <(printf 'GET / HTTP/1.0\r\n\r\n'; sleep 2) | grep -q reached"; }
synced() { docker logs "$prefix-sync" 2>&1; }
logged() { synced | grep -q "$1"; }

# bakers gives the Headscale a sign-in client and knows nothing else of it.
own=$(world own "https://$domain")
of() { jq -r ".$1" <<<"$own"; }
docker exec -w "/var/www/html/$state" "$web" mkcert -cert-file own.pem -key-file own-key.pem "$domain" 2>/dev/null
docker exec "$web" chmod 644 "/var/www/html/$state/own-key.pem"
docker run -d --name "$headscale" --network ddev_default --network-alias "$domain" --user root --tmpfs /var/lib/headscale \
  -v "$PWD/$state:/state:ro" -v "$PWD/tests/e2e/vpn/headscale.yaml:/etc/headscale/config.yaml:ro" \
  -e SSL_CERT_FILE=/state/rootCA.pem -e HEADSCALE_SERVER_URL="https://$domain" -e HEADSCALE_OIDC_ISSUER="https://$site.ddev.site/" \
  -e HEADSCALE_OIDC_CLIENT_ID="$(of login_id)" -e HEADSCALE_OIDC_CLIENT_SECRET="$(of login_secret)" \
  headscale/headscale:v0.30.0-alpha.1-debug serve >/dev/null
wait_for 20 hs users list || { docker logs --tail 5 "$headscale" >&2; fail "the workspace's Headscale does not start"; }
headscale_ip=$(docker inspect -f '{{.NetworkSettings.Networks.ddev_default.IPAddress}}' "$headscale")
own_key=$(hs api keys create --expiry 1h 2>/dev/null | tail -n 1)
# connect <file> <key id> <key secret>: a connection of the CLI with an API key.
connect() {
  cat >"$state/$1" <<JS
// @bakers-schema-version 1
export default {
  schema_version: 1,
  site: { base_url: 'https://$site.ddev.site', jsonapi_prefix: '/jsonapi' },
  plugins: [
    { plugin: '@bakers-build/addon-essentials' },
    { plugin: '@dropsh/plugin-oauth2', export: 'oauth2Plugin', with: {
      id: 'bakers', default: true, type: 'oauth2_client_credentials', scope: 'bb:session',
      client_id: '$2', client_secret: '$3', token_url: 'https://$site.ddev.site/oauth/token',
    } },
  ],
};
JS
  chmod 600 "$state/$1"
}
connect connection.config.js "$(of key_id)" "$(of key_secret)"
connection=/var/www/html/$state/connection.config.js
sign_in="node bakers-cli/bin/bakers auth login --config '$connection' --provider bakers"
join_network="node bakers-cli/bin/bakers tailscale up --config '$connection'"
node_ box & node_ lead & node_ mate & node_ stranger & wait
on box useradd --create-home bakers

# --- Members of any rank sign in; an account of another workspace does not.
bakers_up=1 login lead north-lead & lead=$!
login mate north-contributor & mate=$!
login stranger south-lead & stranger=$!
wait $lead || fail "north-lead login"; wait $mate || fail "north-contributor login"; wait $stranger || true
wait_for 20 on lead tailscale status --peers=false || fail "north-lead is not connected"
wait_for 20 on mate tailscale status --peers=false || fail "north-contributor is not connected"
nodes | jq -e '[.[].name] | sort == ["lead", "mate"]' >/dev/null || fail "not exactly the two members' devices"
pass "members sign in, an account of another workspace gets no device"
wait_for 10 grep -q "^Connected to https://$domain" "$work/up-lead.log" || fail "bakers tailscale up does not report the join"
on lead bash -c "$join_network" >"$work/up-again.log" 2>&1 || fail "bakers tailscale up fails on a connected computer"
grep -q "already connected to https://$domain" "$work/up-again.log" || fail "bakers tailscale up does not see the connection"
pass "north-lead joined through bakers tailscale up, a second one changes nothing"

# --- The machine asks through its runner; the sync admits it. No key on either side.
# join [<node> <connection> <runner> <machine>]
join() {
  local node=${1:-box} connection=${2:-$connection} runner=${3:-vpn-e2e} machine=${4:-$machine}
  docker exec -i "$prefix-$node" node --input-type=module - >"$work/own-join.log" 2>&1 <<JS
import { createBbConnectionClient, loadBbConfig } from '/var/www/html/bakers-cli/core/dist/src/index.js';
import { DrupalBbRemote } from '/var/www/html/bakers-cli/addons/remote-drupal/dist/src/index.js';
import { checkVpn, joinVpn } from '/var/www/html/bakers-cli/addons/tailscale/dist/src/vpn.js';
const connection = await loadBbConfig({ resolveBases: ['/var/www/html/bakers-cli/host/'] }, { explicit: '$connection' });
const remote = new DrupalBbRemote(await createBbConnectionClient(connection));
const log = (_, text) => console.log(text);
const context = {
  vpn: { session: () => remote.vpnSession('$runner'), join: (id) => remote.vpnJoin('$runner', id) },
  machineId: '$machine', logger: { info: log, warn: log },
};
await joinVpn(context);
// The runner waits in the background; this process ends once it has joined or given up.
process.once('beforeExit', async () => log({}, (await checkVpn(context)).text));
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
on box bash -c "$sign_in" >"$work/own-auth.log" 2>&1 || fail "the runner cannot sign in to bakers"
join || fail "the machine did not join"
machine_node() { nodes | jq -c --arg host "bb-$machine" '[.[] | select((.owner.tags // []) | index("tag:bb-machine"))] | if length == 1 and .[0].name == $host then .[0] else empty end'; }
machine_node | jq -e --arg tag "tag:bb-m-$(of machine_uuid)" '.owner.tags | index($tag)' >/dev/null || fail "no single node with the machine's tags"
pass "the machine joined as bb-$machine with its tags, without a client secret; runner check: vpn: ok"

# --- Only who sees the machine, only port 22.
on box bash -c "node -e 'require(\"http\").createServer((q, r) => r.end(\"reached\")).listen(80)' >/dev/null 2>&1 &"
wait_for 45 ssh_ lead bakers || fail "north-lead cannot ssh"
on box curl -s localhost | grep -q reached || fail "port 80 has no listener"
if ssh_ lead root || port80 lead; then fail "north-lead reaches more than ssh as bakers"; fi
if ssh_ mate bakers || port80 mate; then fail "a member who does not see the machine reaches it"; fi
pass "north-lead gets ssh as bakers only, a member who does not see the machine gets nothing"

# --- SSH user: a set user gets in and bakers no longer, within 60 s.
on box useradd --create-home coder
start=$SECONDS
world ssh-user coder
only_coder() { ssh_ lead coder && ! ssh_ lead bakers; }
wait_for 60 only_coder || fail "north-lead does not get in as coder alone"
took=$((SECONDS - start)); [ $took -lt 60 ] || fail "the SSH user took $took s"
if ssh_ lead root || ssh_ mate coder; then fail "the SSH user opens more than its own sign-in"; fi
logged ssh_user_changed || fail "the changed SSH user is not logged"
world ssh-user bakers
only_bakers() { ssh_ lead bakers && ! ssh_ lead coder; }
wait_for 60 only_bakers || fail "north-lead does not get in as bakers alone again"
pass "the machine's SSH user gets in after $took s and bakers is refused, setting it back restores bakers"

# --- Southside attaches: its member reaches its machine through the same sync, others gain nothing.
south_own=$(world attach)
connect south.config.js "$(jq -r .key_id <<<"$south_own")" "$(jq -r .key_secret <<<"$south_own")"
south_connection=/var/www/html/$state/south.config.js
node_ southbox & node_ south & node_ both & node_ nobody & wait
on southbox useradd --create-home bakers
on southbox bash -c "${sign_in/"$connection"/"$south_connection"}" >"$work/south-auth.log" 2>&1 || fail "Southside's runner cannot sign in to bakers"
login south south-contributor & south=$!
login both both-bakeries & both=$!
login nobody no-bakery & nobody=$!
wait $south || fail "south-contributor login"; wait $both || fail "both-bakeries login"; wait $nobody || true
has() { nodes | jq -e --arg name "$1" 'any(.[]; .name == $name)' >/dev/null; }
wait_for 20 has south || fail "the attached workspace's member has no device"
wait_for 20 has both || fail "the member of both workspaces has no device"
has nobody && fail "a member of neither workspace has a device"
pass "a member of the attached workspace signs in, a member of neither gets no device"
join southbox "$south_connection" vpn-e2e-south south-box || fail "the attached workspace's machine did not join"
wait_for 45 ssh_ south bakers south-box || fail "south-contributor cannot ssh to their machine"
if ssh_ both bakers south-box || ssh_ mate bakers south-box || ssh_ south bakers; then fail "someone reaches a machine they do not see"; fi
pass "the attached workspace's machine joined, only the person who sees it gets in"
start=$SECONDS
world detach
south_gone() { ! ssh_ south bakers south-box && ! has south; }
wait_for 60 south_gone || fail "access or the device of south-contributor outlives the detach"
took=$((SECONDS - start)); [ $took -lt 60 ] || fail "the detach took $took s"
# Two more cycles of the sync.
sleep 30
has both || fail "the member of both workspaces lost their device"
has mate || fail "a member of the owner lost their device"
pass "the detach ended access and removed the device after $took s, a member of both keeps theirs"
# The stages below count the devices of the owner's people alone.
for id in $(nodes | jq '.[] | select(.name == "both" or .name == "bb-south-box") | .id | tonumber'); do
  hs nodes delete --force "$id" >/dev/null
done

# --- A runner that takes another name gets its own back, and access follows the machine's tag.
on box tailscale set --hostname bb-other-machine
renamed() { nodes | jq -e 'any(.[]; .name == "bb-other-machine")'; }
wait_for 10 renamed || fail "the machine did not take the other name"
restored() { [ -n "$(machine_node)" ]; }
wait_for 45 restored || fail "the machine keeps another name"
hs policy get | grep -q other-machine && fail "the policy names the other machine"
wait_for 45 ssh_ lead bakers || fail "no ssh after the name was corrected"
pass "a renamed machine gets its own name back and no rule under the other"

# --- Joining again replaces the machine's node.
before=$(machine_node | jq -r .id)
on box tailscale logout
join || fail "the machine did not join again"
wait_for 45 ssh_ lead bakers || fail "no ssh after joining again"
[ -n "$(machine_node)" ] || fail "joining again left two nodes or a wrong name"
pass "joining again leaves one node (was $before, is $(machine_node | jq -r .id))"

# --- The sync stays with the address it started with: another one is not used, a cleared one ends all access.
gone() { ! ssh_ lead bakers; }
world server https://elsewhere.example.org
wait_for 45 logged 'login server changed' || fail "the changed login server is not logged"
ssh_ lead bakers || fail "a changed login server ended access"
pass "a changed login server is logged and changes nothing"
world server
wait_for 60 gone || fail "north-lead still gets in after the login server was cleared"
nodes | jq -e 'length == 3' >/dev/null || fail "clearing the login server removed a member's device"
world server "https://$domain"
wait_for 60 ssh_ lead bakers || fail "no ssh after the login server was set again"
pass "clearing the login server ends access, setting it again restores it"

# --- Losing sight ends access within 60 s, a block removes the device.
start=$SECONDS
world leave
wait_for 60 gone || fail "north-lead still gets in after 60 s"
took=$((SECONDS - start)); [ $took -lt 60 ] || fail "revocation took $took s"
pass "leaving the team ended access after $took s"
world block
no_lead() { nodes | jq -e 'all(.[]; .name != "lead")'; }
wait_for 60 no_lead || fail "the blocked account keeps its device"
nodes | jq -e 'length == 2' >/dev/null || fail "more than the blocked account's device is gone"
pass "the blocked account's device is deleted, the others stay"

# --- Nothing secret in the logs.
synced >"$work/own-sync.log"
if grep -hE 'hskey-(authreq|api|client)' "$work/own-sync.log" "$work/own-join.log"; then fail "a key or login ID is logged"; fi
pass "no login ID or key in the logs of the sync and the runner"
