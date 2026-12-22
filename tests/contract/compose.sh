#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Compose-rendering contract for the deployed stack.
#
#   bash tests/contract/compose.sh
#
# Renders docker-compose.yml + the Traefik ingress overlay with dummy
# environment values (`docker compose config`, no real secrets, nothing
# started) and asserts:
#   - no plaintext secret leaks into the rendered output
#   - no separate mcp service renders; /mcp is Drupal's mcp_server
#   - the standalone operator file (docker/compose/) renders from its .env.example,
#     requires its inputs and is the one the self-hosting docs show
#   - the `install` profile (site:install, DROPS the DB) is not active on a
#     normal render
#   - Traefik is the only ingress overlay (the preview routes layer on it), and no removed keytec variable
#     (content recipe, per-user consumer secrets, GitLab token) renders
#   - `/oauth/register` is rate-limited in the baked nginx config
#   - the web installer `/core/install.php` (and `/install.php`) answers 404 in the
#     baked nginx config
#   - the docs-build image stage copies the bakers-cli files the docs build reads
#   - the docs image disallows indexing on every DOCS_DOMAIN but bakers.build
#   - the `previews` profile runs frps for HTTP vhosts only behind the nginx gate, with
#     wildcard routes in both stacks; only prod enables it, on a zone outside bakers.build
#   - the merge gate's e2e overlay (docker/e2e/compose.yml) renders, publishes
#     no port, keeps config/sync out of its recipe world and leaks no secret
# ---------------------------------------------------------------------------
set -euo pipefail

ROOT="$(git rev-parse --show-toplevel)"
cd "$ROOT"

fail() { echo "FAIL: $*" >&2; exit 1; }
pass() { echo "ok: $*"; }

# The image build retries a throttled `composer install` (HTTP 429 from a dist host exits 100).
# Stubbed composer/sleep in a temp PATH: $STUB_FAILS failing calls, then success.
[ -f docker/php/composer-install.sh ] || fail "docker/php/composer-install.sh missing"
stub_dir="$(mktemp -d)"
cat > "$stub_dir/composer" <<'SH'
#!/bin/sh
echo "$*" >> "$STUB_LOG"
[ "$(wc -l < "$STUB_LOG")" -gt "$STUB_FAILS" ] || exit 100
SH
printf '#!/bin/sh\necho "$1" >> "$SLEEP_LOG"\n' > "$stub_dir/sleep"
chmod +x "$stub_dir/composer" "$stub_dir/sleep"
retry_case() { # <failing calls> <want exit> <want calls> <want sleeps>
  rm -f "$stub_dir/calls" "$stub_dir/sleeps"; touch "$stub_dir/calls" "$stub_dir/sleeps"
  local code=0
  PATH="$stub_dir:$PATH" STUB_LOG="$stub_dir/calls" SLEEP_LOG="$stub_dir/sleeps" STUB_FAILS="$1" \
    sh docker/php/composer-install.sh --no-dev --prefer-dist >/dev/null 2>&1 || code=$?
  [ "$code" = "$2" ] || fail "composer-install with $1 failing calls exited $code, want $2"
  [ "$(wc -l < "$stub_dir/calls")" = "$3" ] || fail "composer-install with $1 failing calls ran composer $(wc -l < "$stub_dir/calls") times, want $3"
  [ "$(wc -l < "$stub_dir/sleeps")" = "$4" ] || fail "composer-install with $1 failing calls slept $(wc -l < "$stub_dir/sleeps") times, want $4"
  grep -qvx 'install --no-dev --prefer-dist' "$stub_dir/calls" && fail "composer-install changed the composer arguments"
  true
}
retry_case 0 0 1 0
retry_case 1 0 2 1
retry_case 9 100 3 2
rm -rf "$stub_dir"
pass "composer-install retries a failed install twice and keeps a real failure's exit status"

# Both php stages install through the retry helper; composer auth stays in the secret-mount RUN.
grep -q '^COPY --chmod=0755 docker/php/composer-install.sh /usr/local/bin/composer-install$' Dockerfile \
  || fail "Dockerfile does not install docker/php/composer-install.sh as composer-install"
! grep -vE '^[[:space:]]*#' Dockerfile | grep -n 'composer install' || fail "Dockerfile runs composer install without the retry helper"
[ "$(grep -c 'composer-install --no' Dockerfile)" = 2 ] || fail "not both php stages call composer-install"
! grep -nE '^(ENV|ARG).*COMPOSER_AUTH' Dockerfile || fail "COMPOSER_AUTH is baked into an image layer"
awk '/COMPOSER_AUTH/ && !/export COMPOSER_AUTH="\$\(cat \/run\/secrets\/composer_auth\)"/ && !/^#/' Dockerfile | grep -q . \
  && fail "COMPOSER_AUTH is used outside the secret-mount RUN"
pass "both php stages install through composer-install; auth only in the secret mount"

render() {
  local overlay="$1"; shift
  COMPOSE_PROJECT_NAME=bakers-contract DOMAIN=dummy.example.test \
  STACK_NAME=dummy-stack \
  DB_NAME=dummy DB_USER=dummy DB_PASSWORD=dummy-pw DB_ROOT_PASSWORD=dummy-root-pw \
  DRUPAL_HASH_SALT=dummy-salt \
  REGISTRY_IMAGE_PHP=dummy/php:dummy REGISTRY_IMAGE_NGINX=dummy/nginx:dummy \
  REGISTRY_IMAGE_E2E=dummy/e2e:dummy REGISTRY_IMAGE_DOCS=dummy/docs:dummy \
  DOCS_DOMAIN=docs.example.test DOCS_ALIAS_DOMAIN=www.docs.example.test \
    docker compose -f docker-compose.yml -f "$overlay" "$@" config ${RENDER_FORMAT:+--format=$RENDER_FORMAT}
}

# Run-log storage: SaaS pins the flag off even when the shell sets it.
flag_of() {
  RENDER_FORMAT=json "$@" | python3 -c '
import json, sys
s = json.load(sys.stdin)["services"]
print(" ".join(sorted({s[n]["environment"].get("FEATURE_FLAG_RUN_LOG_STORAGE", "unset") for n in ("php", "cron", "deploy", "install") if n in s})))
'
}
[ "$(FEATURE_FLAG_RUN_LOG_STORAGE=1 flag_of render docker-compose.traefik.yml)" = "0" ] \
  || fail "SaaS stack does not pin FEATURE_FLAG_RUN_LOG_STORAGE=0 on php, cron and deploy"
[ "$(FEATURE_FLAG_RUN_LOG_STORAGE=1 flag_of render docker-compose.traefik.yml --profile install)" = "0" ] \
  || fail "SaaS install service does not pin the run-log flag off"
pass "run-log storage flag is pinned off in SaaS"

# The operator compose file (docker/compose/) is standalone: it renders from its own
# filled .env.example alone, with no ambient environment and no other compose file.
RENDER_FORMAT=json render docker-compose.traefik.yml --profile install > "${TMPDIR:-/tmp}/bakers-base.json"
BASE_JSON="${TMPDIR:-/tmp}/bakers-base.json" python3 <<'PYTEST'
import json, os, re, shutil, subprocess, tempfile
src = "docker/compose"
required = dict(BAKERS_VERSION="1.2.3", DOMAIN="app.example.test", ADMIN_EMAIL="admin@example.test",
    DB_PASSWORD="dummy-pw", DB_ROOT_PASSWORD="dummy-root-pw", HASH_SALT="dummy-salt",
    MAIL_SMTP_DSN="smtp://smtp.example.test:587", MAIL_FROM_ADDRESS="sender@example.test")
example = open(f"{src}/.env.example").read()
keys = re.findall(r"^([A-Z_][A-Z0-9_]*)=", example, re.M)
assert set(required) <= set(keys), f"missing in .env.example: {set(required) - set(keys)}"
work = tempfile.mkdtemp()
shutil.copy(f"{src}/docker-compose.yml", work)
shutil.copy(f"{src}/traefik.yml", work)

def run(values, *args, files=("docker-compose.yml",)):
    lines = [l for l in example.splitlines() if not re.match(r"^[A-Z_][A-Z0-9_]*=", l) or l.split("=")[0] not in values]
    lines += [f"{k}={v}" for k, v in values.items()]
    open(f"{work}/.env", "w").write("\n".join(lines) + "\n")
    cmd = ["docker", "compose", "--project-name", "bakers-operator"]
    for f in files:
        cmd += ["-f", f]
    env = {"PATH": os.environ["PATH"], "HOME": os.environ.get("HOME", work)}
    return subprocess.run(cmd + list(args), cwd=work, env=env, capture_output=True, text=True)

r = run(required, "--profile", "install", "config", "--format", "json")  # no install profile: renders the same
assert r.returncode == 0, r.stderr
assert "BB_SELF_HOSTED" not in r.stdout, "the operator stack still sets a self-hosted mode switch"
c = json.loads(r.stdout)
s = c["services"]
assert set(s) == {"init-perms", "db", "deploy", "php", "nginx", "cron"}, set(s)
assert s["php"]["image"] == "ghcr.io/bakers-build/bakers-build/php:1.2.3"
assert s["nginx"]["image"] == "ghcr.io/bakers-build/bakers-build/nginx:1.2.3"
subnet = c["networks"]["internal"]["ipam"]["config"][0]["subnet"]
assert subnet == "172.30.42.0/24", subnet
for name in ("deploy", "php", "cron"):
    e = s[name]["environment"]
    # Empty by default: settings.container.php then trusts any private-network proxy.
    assert e["TRUSTED_PROXY_SUBNET"] == "", name
    assert e["DRUPAL_HASH_SALT"] == "dummy-salt", name
    assert e["DOMAIN"] == "app.example.test", name
    assert e["FEATURE_FLAG_RUN_LOG_STORAGE"] == "0", name
    assert not s[name].get("ports"), name
assert not s["db"].get("ports")
assert [(p["host_ip"], str(p["published"]), p["target"]) for p in s["nginx"]["ports"]] == [("127.0.0.1", "8080", 80)]
assert s["deploy"]["environment"]["ADMIN_EMAIL"] == "admin@example.test"
for name in ("php", "cron"):
    assert s[name]["environment"]["MAIL_SMTP_DSN"] == "smtp://smtp.example.test:587", name

base = json.load(open(os.environ["BASE_JSON"]))["services"]
script = ["/var/www/html/scripts/deploy/site-deploy.sh"]
assert s["deploy"]["command"] == script, s["deploy"]["command"]
assert base["deploy"]["command"] == script, "docker-compose.yml deploy does not run site-deploy.sh"
assert s["cron"]["command"] == ["/var/www/html/scripts/deploy/site-cron.sh"], s["cron"]["command"]
# Operators read and fill these files; they speak of bakers, not of the framework underneath.
assert "drupal" not in example.lower() and "drush" not in example.lower(), ".env.example names Drupal or Drush"
assert "drush" not in open(f"{src}/docker-compose.yml").read().lower(), "the operator compose file runs drush itself"

r = run({**required, "TRUSTED_PROXY_SUBNET": "172.18.0.0/16"}, "config", "--format", "json")
assert r.returncode == 0, r.stderr
assert {json.loads(r.stdout)["services"][n]["environment"]["TRUSTED_PROXY_SUBNET"] for n in ("php", "cron", "deploy")} == {"172.18.0.0/16"}

r = run({**required, "FEATURE_FLAG_RUN_LOG_STORAGE": "1"}, "config", "--format", "json")
assert r.returncode == 0, r.stderr
assert {json.loads(r.stdout)["services"][n]["environment"]["FEATURE_FLAG_RUN_LOG_STORAGE"] for n in ("php", "cron", "deploy")} == {"1"}

for name in required:
    r = run({**required, name: ""}, "config", "-q")
    assert r.returncode != 0, f"Missing {name} was accepted"
    assert name in r.stderr, r.stderr

r = run(required, "config", "--format", "json", files=("docker-compose.yml", "traefik.yml"))
assert r.returncode == 0, r.stderr
c = json.loads(r.stdout)
t = c["services"]["traefik"]
assert {str(p["published"]) for p in t["ports"]} == {"80", "443"}
assert "internal" in t["networks"]
assert "traefik.http.routers.bakers.rule" in c["services"]["nginx"]["labels"]

for doc, file in (("docs/self-hosting/server.md", "docker-compose.yml"), ("docs/self-hosting/server.md", ".env.example"), ("docs/self-hosting/reverse-proxy.md", "traefik.yml")):
    assert open(f"{src}/{file}").read() in open(doc).read(), f"{doc} does not show {src}/{file} verbatim"
shutil.rmtree(work)
PYTEST
pass "operator compose file is standalone, trusts a private proxy, requires its inputs and matches the docs"

# The hosted stack, like the operator one: its own host and its own salt. The proxy sits on
# a shared host network, so settings.container.php trusts private peers, not a pinned subnet.
BASE_JSON="${TMPDIR:-/tmp}/bakers-base.json" python3 <<'PYTEST'
import json, os, subprocess
c = json.load(open(os.environ["BASE_JSON"]))
s = c["services"]
assert not c["networks"]["internal"].get("ipam", {}).get("config"), "the hosted stack pins a subnet that may clash on a shared host"
for name in ("deploy", "install", "php", "cron"):
    e = s[name]["environment"]
    assert e.get("DOMAIN") == "dummy.example.test", name
    assert "TRUSTED_PROXY_SUBNET" not in e, name
assert all("NGINX_ERROR_LOG_LEVEL" not in v.get("environment", {}) for v in s.values()), "a service sets the nginx error log level"
env = {**os.environ, "COMPOSE_PROJECT_NAME": "bakers-contract", "DOMAIN": "dummy.example.test", "STACK_NAME": "dummy-stack",
       "DB_NAME": "dummy", "DB_USER": "dummy", "DB_PASSWORD": "dummy-pw", "DB_ROOT_PASSWORD": "dummy-root-pw",
       "DRUPAL_HASH_SALT": "dummy-salt",
       "REGISTRY_IMAGE_PHP": "dummy/php:dummy", "REGISTRY_IMAGE_NGINX": "dummy/nginx:dummy"}
for name in ("DOMAIN", "DRUPAL_HASH_SALT"):
    r = subprocess.run(["docker", "compose", "-f", "docker-compose.yml", "-f", "docker-compose.traefik.yml", "--profile", "install", "config", "-q"],
                       env={**env, name: ""}, capture_output=True, text=True)
    assert r.returncode != 0, f"the hosted stack renders without {name}"
    assert name in r.stderr, r.stderr
PYTEST
pass "hosted stack requires DOMAIN and DRUPAL_HASH_SALT, pins no subnet and logs no debug"

# site-deploy.sh installs only a reachable, empty database and updates only an installed one.
python3 <<'PYTEST'
import os, subprocess, tempfile
work = tempfile.mkdtemp()
log = f"{work}/drush.log"
stub = f"{work}/drush"
open(stub, "w").write("""#!/bin/sh
echo "$*" >> "$LOG"
case "$1" in
  sql:query)
    [ "$DB_UP" = 1 ] || { echo "ERROR 2002: Can't connect to server" >&2; exit 1; }
    case "$*" in *"'config'"*) echo "$HAS_CONFIG" ;; *) echo "$TABLES" ;; esac ;;
  *)
    echo "drush output for $*"; echo " [notice] Drupal says $*" >&2
    if [ -n "$FAIL_ON" ]; then case "$*" in *"$FAIL_ON"*) exit 1 ;; esac; fi ;;
esac
""")
os.chmod(stub, 0o755)
def run(db_up, tables, has_config, admin="admin@example.test", fail_on="", vpn=""):
    open(log, "w").close()
    env = {"PATH": os.environ["PATH"], "DRUSH": stub, "LOG": log, "OAUTH_KEYS": f"{work}/keys",
           "DB_UP": db_up, "TABLES": tables, "HAS_CONFIG": has_config, "ADMIN_EMAIL": admin, "DOMAIN": "app.example.test", "FAIL_ON": fail_on, "VPN_DOMAIN": vpn}
    r = subprocess.run(["sh", "scripts/deploy/site-deploy.sh"], env=env, capture_output=True, text=True)
    if r.returncode == 0:
        out = r.stdout + r.stderr
        assert all(l.startswith("[bakers] ") for l in out.splitlines()), out
        assert "drush" not in out.lower() and "drupal" not in out.lower(), out
    return r, open(log).read()
r, calls = run("0", "0", "0")
assert r.returncode != 0 and "site:install" not in calls and "deploy" not in calls.replace("sql:query", ""), (r, calls)
assert "ERROR 2002: Can't connect to server" in r.stderr, "an unreachable database shows why"
r, calls = run("1", "0", "0")
assert r.returncode == 0, r.stderr
# drush hands the client a --defaults-file, so the image's my.cnf.d TLS opt-out never applies.
queries = [l for l in calls.splitlines() if l.startswith("sql:query")]
assert queries and all("--extra=--skip-ssl" in l for l in queries), calls
assert "site:install --existing-config --account-mail=admin@example.test\n" in calls, calls
assert "admin@example.test" in r.stdout and "account-pass" not in r.stdout, r.stdout
r, calls = run("1", "0", "0", admin="")
assert r.returncode != 0 and "site:install" not in calls, calls
r, calls = run("1", "57", "1")
assert r.returncode == 0, r.stderr
assert "-y deploy" in calls and "site:install" not in calls, calls
assert "sql:dump" not in calls, "the dump runs before the update, not inside it"
r, calls = run("1", "57", "1", fail_on="-y deploy")
assert r.returncode != 0 and "drush output for -y deploy" in r.stderr and "[bakers] " in r.stderr, r
# A failure while the development module is on still takes it off again.
for step in ("-y devel-entity-updates", "-y config:import"):
    r, calls = run("1", "57", "1", fail_on=step)
    assert r.returncode != 0, (step, r)
    assert calls.splitlines()[-1] == "-y pm:uninstall devel_entity_updates devel", (step, calls)
r, calls = run("1", "57", "1")
assert "pm:uninstall" not in calls, calls
r, calls = run("1", "3", "0")
assert r.returncode != 0 and "site:install" not in calls and "-y deploy" not in calls, calls
# The Headscale login client is written only on a stack that runs the vpn profile.
for args in (("1", "57", "1"), ("1", "0", "0")):
    r, calls = run(*args)
    assert r.returncode == 0 and "bb:vpn-client" not in calls, calls
    r, calls = run(*args, vpn="vpn.example.test")
    assert r.returncode == 0 and calls.splitlines()[-1] == "bb:vpn-client", calls
r, calls = run("1", "57", "1", vpn="vpn.example.test", fail_on="bb:vpn-client")
assert r.returncode != 0, calls
PYTEST
pass "site-deploy.sh installs only an empty database and updates only an installed site"

# Every stack uses the same Traefik overlay; a second ingress overlay is drift. The preview
# overlay only adds the preview routes on top of it.
overlays="$(ls docker-compose.*.yml | tr '\n' ' ')"
[ "$overlays" = "docker-compose.previews.yml docker-compose.traefik.yml docker-compose.vpn.yml " ] \
  || fail "expected docker-compose.traefik.yml as the only ingress overlay (plus the preview and vpn routes), found: $overlays"
[ "$(grep -oE 'docker-compose\.[a-z]+\.yml' komodo/bakers.toml | grep -vE '^docker-compose.(previews|vpn).yml$' | sort -u)" = "docker-compose.traefik.yml" ] \
  || fail "komodo/bakers.toml must name docker-compose.traefik.yml as its only ingress overlay"
grep -oE '"docker-compose\.traefik\.yml", "docker-compose\.previews\.yml"' komodo/bakers.toml >/dev/null \
  || fail "komodo/bakers.toml layers the preview routes without the Traefik overlay beneath them"

for overlay in docker-compose.traefik.yml; do
  out="$(render "$overlay")"

  echo "$out" | grep -q '^  mcp:' \
    && fail "$overlay: a separate mcp service renders; /mcp belongs to Drupal"

  # No secret-bearing line renders without the injected dummy value.
  if echo "$out" | grep -E 'DB_PASSWORD|DB_ROOT_PASSWORD|DRUPAL_HASH_SALT' \
       | grep -Ev 'dummy'; then
    fail "$overlay: a secret-bearing line rendered without the injected dummy value"
  fi

  # install profile (site:install, DROPS the DB) must never be implicitly
  # active: a normal render (no --profile install) must not include it.
  echo "$out" | grep -q '^  install:' \
    && fail "$overlay: 'install' service is active on a normal render (profile gate broken)"

  # BB-688: nginx must wire the OAuth discovery extra-conf, or
  # /.well-known/oauth-* 404s through Komodo even though Drupal serves it.
  nginx_block="$(echo "$out" | awk '/^  nginx:/{f=1} f && /^  [a-z]/ && !/^  nginx:/{f=0} f')"
  echo "$nginx_block" | grep -q 'NGINX_SERVER_EXTRA_CONF_FILEPATH: /etc/nginx/oauth-discovery.conf' \
    || fail "$overlay: nginx service is missing NGINX_SERVER_EXTRA_CONF_FILEPATH for OAuth discovery"

  # Removed keytec leftovers must not come back through compose or the stacks.
  removed='DEPLOY_CONTENT_RECIPE|BB_CONSUMER_SECRET_|BB_GITLAB_TOKEN_KEYTEC|ensure-oauth'
  if echo "$out" | grep -E "$removed" || grep -E "$removed" komodo/bakers.toml; then
    fail "$overlay: a removed variable or the consumer seed is still wired"
  fi

  pass "$overlay renders with no mcp service and no leaked secret"

  # The public docs host is opt-in by profile: only stacks that set COMPOSE_PROFILES=docs run it.
  echo "$out" | grep -q '^  docs:' && fail "$overlay: 'docs' service is active without the docs profile"
  out="$(render "$overlay" --profile docs)"
  docs_block="$(echo "$out" | awk '/^  docs:/{f=1} f && /^  [a-z]/ && !/^  docs:/{f=0} f')"
  echo "$docs_block" | grep -q 'image: dummy/docs:dummy' || fail "$overlay: docs service does not run REGISTRY_IMAGE_DOCS"
  echo "$docs_block" | grep -q 'DOCS_DOMAIN: docs.example.test' || fail "$overlay: docs container does not get DOCS_DOMAIN"
  echo "$docs_block" | grep -qF 'Host(`docs.example.test`) || Host(`www.docs.example.test`)' \
    || fail "$overlay: docs router does not match DOCS_DOMAIN and DOCS_ALIAS_DOMAIN"
  echo "$docs_block" | grep -qF 'redirectregex.permanent: "true"' || fail "$overlay: docs router has no permanent www redirect"
  echo "$docs_block" | grep -qF 'traefik_proxy' || fail "$overlay: docs service is not on traefik_proxy"
  pass "$overlay renders the docs host only under the docs profile"

  # The private-network policy sync is opt-in by profile, publishes no port and bakes in no key.
  REGISTRY_IMAGE_TAILNET_SYNC=dummy/tailnet-sync:dummy RENDER_FORMAT=json render "$overlay" | python3 -c '
import json, sys
assert "tailnet-sync" not in json.load(sys.stdin)["services"], "tailnet-sync runs without the vpn profile"
' || fail "$overlay: tailnet-sync is active without the vpn profile"
  REGISTRY_IMAGE_TAILNET_SYNC=dummy/tailnet-sync:dummy VPN_API_URL=https://vpn.example.test \
    RENDER_FORMAT=json render "$overlay" --profile vpn | python3 -c '
import json, sys
s = json.load(sys.stdin)["services"]["tailnet-sync"]
assert s["image"] == "dummy/tailnet-sync:dummy", s["image"]
assert s["profiles"] == ["vpn"], s["profiles"]
assert not s.get("ports") and not s.get("expose"), "tailnet-sync publishes a port"
assert set(s["networks"]) == {"internal"}, s["networks"]
env = s["environment"]
assert set(env) == {"VISIBILITY_FILE", "VPN_API_URL", "VPN_API_KEY", "VPN_DOMAIN"}, env
assert env["VISIBILITY_FILE"] == "/vpn-state/machine-visibility.json" and env["VPN_API_URL"] == "https://vpn.example.test", env
assert env["VPN_API_KEY"] == "", "a key has a default value"
vols = [(v["source"], v["target"], v.get("read_only", False)) for v in s["volumes"]]
assert vols == [("vpn_state", "/vpn-state", True)], vols
' || fail "$overlay: tailnet-sync under the vpn profile is not image, profile, internal network, read-only visibility volume and env only"
  pass "$overlay renders tailnet-sync only under the vpn profile, without ports or keys, reading the visibility volume read-only"
done

# Only develop and prod serve the docs; every other stack leaves the profile off.
for stack in bakers-develop bakers-prod; do
  # grep without -q reads to the end: under pipefail, an early exit can SIGPIPE sed and fail.
  sed -n "/^name = \"$stack\"\$/,/^\[\[stack/p" komodo/bakers.toml \
    | grep -E '^COMPOSE_PROFILES=docs(,previews(,vpn)?)?$' >/dev/null || fail "komodo/bakers.toml: $stack does not enable the docs profile"
done
[ "$(grep -cE '^COMPOSE_PROFILES=docs(,previews(,vpn)?)?$' komodo/bakers.toml)" = 2 ] \
  || fail "komodo/bakers.toml: a stack other than develop and prod enables the docs profile"
pass "komodo/bakers.toml enables the docs host on develop and prod only"


# The shared preview server: frps under the `previews` profile, gated by nginx (previews.conf),
# routed by its own Traefik overlay; only prod runs it, on a zone outside bakers.build.
PREVIEW_DOMAIN=preview.example.test PREVIEW_PLUGIN_SECRET=dummy-plugin-secret \
  RENDER_FORMAT=json render docker-compose.traefik.yml > "${TMPDIR:-/tmp}/bakers-plain.json"
PREVIEW_DOMAIN=preview.example.test PREVIEW_PLUGIN_SECRET=dummy-plugin-secret \
  PREVIEW_APP_URL=https://app.example.test PREVIEW_ROUTE_LIMIT=5 PREVIEW_BANDWIDTH=1MB \
  RENDER_FORMAT=json render docker-compose.traefik.yml -f docker-compose.previews.yml --profile previews \
  > "${TMPDIR:-/tmp}/bakers-previews.json"
PLAIN_JSON="${TMPDIR:-/tmp}/bakers-plain.json" PREVIEWS_JSON="${TMPDIR:-/tmp}/bakers-previews.json" python3 <<'PYTEST'
import json, os, re, shutil, subprocess, tempfile
plain = json.load(open(os.environ["PLAIN_JSON"]))["services"]
assert "frps" not in plain, "frps runs without the previews profile"
assert not any("previews" in l for l in plain["nginx"].get("labels", {})), "a preview router renders without the overlay"
c = json.load(open(os.environ["PREVIEWS_JSON"]))
s = c["services"]

def check_frps(svc, conf, where):
    assert svc["image"] == "fatedier/frps:v0.72.1", where
    assert "previews" in svc["profiles"], where
    assert not svc.get("ports"), f"{where}: frps publishes a port"
    for line in ('bindPort = 7000', 'vhostHTTPPort = 8080', 'subDomainHost = "preview.example.test"',
                 'allowPorts = [{ single = 1 }]', 'addr = "nginx:80"',
                 'path = "/_preview/frps/dummy-plugin-secret"', 'ops = ["Login", "NewProxy", "CloseProxy"]'):
        assert line in conf, f"{where}: frps config misses {line}"
    for banned in ("webServer", "vhostHTTPSPort", "auth.token", "tcpmuxHTTPConnectPort", "kcpBindPort", "quicBindPort"):
        assert banned not in conf, f"{where}: frps config sets {banned}"

check_frps(s["frps"], c["configs"]["frps"]["content"], "hosted")
for name in ("deploy", "php", "cron"):
    e = s[name]["environment"]
    assert e["PREVIEW_DOMAIN"] == "preview.example.test", name
    assert e["PREVIEW_PLUGIN_SECRET"] == "dummy-plugin-secret", name
    assert (e["PREVIEW_APP_URL"], e["PREVIEW_ROUTE_LIMIT"], e["PREVIEW_BANDWIDTH"]) == ("https://app.example.test", "5", "1MB"), name
# `docker compose config` keeps the `$$` escape; the container gets a single `$`.
labels = {k: v.replace("$$", "$") for k, v in s["nginx"]["labels"].items()}
r = "traefik.http.routers.dummy-stack"
assert labels[f"{r}-previews.rule"] == "HostRegexp(`^[a-z0-9-]+\\.preview.example.test$`)", labels.get(f"{r}-previews.rule")
assert labels[f"{r}-frp.rule"] == "Host(`frp.preview.example.test`)"
assert int(labels[f"{r}-frp.priority"]) > len(labels[f"{r}-previews.rule"]), "the frp host loses to the wildcard"
assert labels["traefik.http.services.dummy-stack-previews.loadbalancer.server.port"] == "8081"
assert labels["traefik.http.services.dummy-stack-frp.loadbalancer.server.port"] == "8082"
assert labels[f"{r}.service"] == "dummy-stack", "the app router does not name its service"
for name in ("previews", "frp"):
    assert labels[f"{r}-{name}.tls.certresolver"] == "letsencrypt-dns", name
    assert labels[f"{r}-{name}.tls.domains[0].main"] == "preview.example.test", name
    assert labels[f"{r}-{name}.tls.domains[0].sans"] == "*.preview.example.test", name

conf = open("docker/nginx/previews.conf").read()
for needle in ("listen 8081;", "listen 8082;", "auth_request /_bakers_gate;", "error_page 401 = @gate_redirect;",
               'proxy_set_header Authorization "";', "proxy_set_header Cookie $gate_cookie;",
               # Relative gate redirects: else nginx sends http://host:8081/ behind TLS.
               "absolute_redirect off;",
               "proxy_hide_header X-Robots-Tag;", 'add_header X-Robots-Tag "noindex, nofollow" always;',
               "location = /~!frp", "resolver 127.0.0.11"):
    assert needle in conf, f"previews.conf misses {needle}"
assert "COPY --chown=root docker/nginx/previews.conf /etc/nginx/conf.d/previews.conf" in open("Dockerfile").read()

toml = open("komodo/bakers.toml").read()
stacks = {m.group(1): m.group(0) for m in re.finditer(r'name = "([^"]+)".*?(?=\n\[\[stack|\Z)', toml, re.S)}
preview_stacks = {"bakers-prod", "bakers-develop"}
for name, stack in stacks.items():
    if name not in preview_stacks:
        assert "previews" not in stack, f"{name} runs previews"
        continue
    assert "COMPOSE_PROFILES=docs,previews" in stack and "docker-compose.previews.yml" in stack, name
    domain = re.search(r"^PREVIEW_DOMAIN=(\S+)$", stack, re.M).group(1)
    assert domain != "bakers.build" and not domain.endswith(".bakers.build"), f"{name}: preview zone {domain} is inside bakers.build"
    assert "PREVIEW_PLUGIN_SECRET=[[" in stack, f"{name}: the plugin secret is not a Komodo variable"

# Self-hosted: the same frps under the profile, and a Traefik overlay with a DNS-01 wildcard.
src = "docker/compose"
work = tempfile.mkdtemp()
for f in ("docker-compose.yml", "traefik.yml", "previews.yml", ".env.example"):
    shutil.copy(f"{src}/{f}", work)
example = open(f"{work}/.env.example").read()
values = dict(BAKERS_VERSION="1.2.3", DOMAIN="app.example.test", ADMIN_EMAIL="admin@example.test",
    DB_PASSWORD="dummy-pw", DB_ROOT_PASSWORD="dummy-root-pw", HASH_SALT="dummy-salt",
    MAIL_SMTP_DSN="smtp://smtp.example.test:587", MAIL_FROM_ADDRESS="sender@example.test",
    PREVIEW_DOMAIN="preview.example.test", PREVIEW_PLUGIN_SECRET="dummy-plugin-secret",
    PREVIEW_DNS_PROVIDER="cloudflare", PREVIEW_APP_URL="https://app.example.test", PREVIEW_ROUTE_LIMIT="5",
    PREVIEW_BANDWIDTH="1MB")
for key in ("PREVIEW_DOMAIN", "PREVIEW_PLUGIN_SECRET", "PREVIEW_DNS_PROVIDER", "PREVIEW_APP_URL", "PREVIEW_ROUTE_LIMIT", "PREVIEW_BANDWIDTH"):
    assert re.search(rf"^#? ?{key}=", example, re.M), f".env.example does not name {key}"
lines = [l for l in example.splitlines() if not re.match(r"^[A-Z_][A-Z0-9_]*=", l) or l.split("=")[0] not in values]
open(f"{work}/.env", "w").write("\n".join(lines + [f"{k}={v}" for k, v in values.items()]) + "\n")
env = {"PATH": os.environ["PATH"], "HOME": os.environ.get("HOME", work)}
cmd = ["docker", "compose", "--project-name", "bakers-operator", "-f", "docker-compose.yml", "-f", "traefik.yml", "-f", "previews.yml"]
r = subprocess.run(cmd + ["--profile", "previews", "config", "--format", "json"], cwd=work, env=env, capture_output=True, text=True)
assert r.returncode == 0, r.stderr
c = json.loads(r.stdout)
s = c["services"]
check_frps(s["frps"], c["configs"]["frps"]["content"], "self-hosted")
for name in ("deploy", "php", "cron"):
    assert s[name]["environment"]["PREVIEW_DOMAIN"] == "preview.example.test", name
    e = s[name]["environment"]
    assert (e["PREVIEW_APP_URL"], e["PREVIEW_ROUTE_LIMIT"], e["PREVIEW_BANDWIDTH"]) == ("https://app.example.test", "5", "1MB"), name
labels = {k: v.replace("$$", "$") for k, v in s["nginx"]["labels"].items()}
assert labels["traefik.http.routers.bakers-previews.rule"] == "HostRegexp(`^[a-z0-9-]+\\.preview.example.test$`)"
assert labels["traefik.http.routers.bakers-frp.rule"] == "Host(`frp.preview.example.test`)"
assert labels["traefik.http.routers.bakers-previews.tls.certresolver"] == "dns"
assert labels["traefik.http.routers.bakers-previews.tls.domains[0].sans"] == "*.preview.example.test"
command = s["traefik"]["command"]
assert "--certificatesresolvers.dns.acme.dnschallenge.provider=cloudflare" in command, command
base = subprocess.run(["docker", "compose", "--project-name", "bakers-operator", "-f", "docker-compose.yml", "-f", "traefik.yml", "config", "--format", "json"],
    cwd=work, env=env, capture_output=True, text=True)
assert base.returncode == 0, base.stderr
assert set(json.loads(base.stdout)["services"]["traefik"]["command"]) <= set(command), "previews.yml drops a Traefik flag of traefik.yml"
assert open(f"{src}/previews.yml").read() in open("docs/self-hosting/previews.md").read(), "docs/self-hosting/previews.md does not show previews.yml verbatim"
shutil.rmtree(work)
PYTEST
pass "previews profile: frps http-only behind the nginx gate, wildcard routes, prod on its own zone"

# Headscale (the private network) under the `vpn` profile: its own Traefik overlay, bakers as
# its OIDC login, a deny-all policy seeded once, and no trace of it while the profile is off.
(
  export VPN_DOMAIN=vpn.example.test VPN_OIDC_CLIENT_SECRET=dummy-oidc-secret REGISTRY_IMAGE_TAILNET_SYNC=dummy/tailnet-sync:dummy
  export PREVIEW_DOMAIN=preview.example.test PREVIEW_PLUGIN_SECRET=dummy-plugin-secret RENDER_FORMAT=json
  # The vpn variables set, profile and overlay off: nothing of the vpn renders.
  render docker-compose.traefik.yml -f docker-compose.previews.yml --profile docs --profile previews > "${TMPDIR:-/tmp}/bakers-novpn.json"
  # The profile alone, without its overlay: it may add the headscale parts and nothing else.
  render docker-compose.traefik.yml -f docker-compose.previews.yml --profile docs --profile previews --profile vpn > "${TMPDIR:-/tmp}/bakers-vpnprofile.json"
  render docker-compose.traefik.yml -f docker-compose.previews.yml -f docker-compose.vpn.yml --profile previews --profile vpn \
    > "${TMPDIR:-/tmp}/bakers-vpn.json"
)
NOVPN_JSON="${TMPDIR:-/tmp}/bakers-novpn.json" VPN_JSON="${TMPDIR:-/tmp}/bakers-vpn.json" \
  VPNPROFILE_JSON="${TMPDIR:-/tmp}/bakers-vpnprofile.json" python3 <<'PYTEST'
import json, os, re, shutil, subprocess, tempfile
plain = open(os.environ["NOVPN_JSON"]).read()
# php and cron always name the visibility file; empty, so Drupal writes nothing.
for name in ("php", "cron"):
    assert json.loads(plain)["services"][name]["environment"]["VPN_VISIBILITY_FILE"] == "", name
for needle in ("headscale", "VPN_", "3478"):
    assert needle not in plain.replace('"VPN_VISIBILITY_FILE": ""', ""), f"{needle} renders while the vpn profile is off"

def without_vpn(c):
    for key in ("services", "configs", "volumes"):
        for name in [n for n in c.get(key, {}) if n.startswith("headscale") or n == "tailnet-sync"]:
            del c[key][name]
    return c
assert without_vpn(json.load(open(os.environ["VPNPROFILE_JSON"]))) == json.loads(plain), "the vpn profile changes more than its own services"
c = json.load(open(os.environ["VPN_JSON"]))

def check_vpn(c, where, router, resolver):
    s = c["services"]
    hs, seed = s["headscale"], s["headscale-policy"]
    assert hs["image"] == "headscale/headscale:v0.30.0-alpha.1", where
    assert seed["image"] == "headscale/headscale:v0.30.0-alpha.1-debug", where
    assert hs["profiles"] == ["vpn"] and seed["profiles"] == ["vpn"], where
    assert hs["depends_on"]["headscale-policy"]["condition"] == "service_completed_successfully", where
    assert [(p["protocol"], str(p["published"]), p["target"]) for p in hs["ports"]] == [("udp", "3478", 3478)], f"{where}: {hs['ports']}"
    assert not seed.get("ports"), where
    for svc in (hs, seed):
        assert [v["target"] for v in svc["volumes"]] == ["/var/lib/headscale"], where
        assert svc["volumes"][0]["source"] == "headscale", where
        assert svc["environment"]["HEADSCALE_OIDC_CLIENT_SECRET"] == "dummy-oidc-secret", where
    conf = c["configs"]["headscale"]["content"]
    for line in ("server_url: https://vpn.example.test", "listen_addr: 0.0.0.0:8080",
                 "metrics_listen_addr: 127.0.0.1:9090",
                 "mode: database", "magic_dns: true", "base_domain: bakers.internal",
                 "stun_listen_addr: 0.0.0.0:3478", "method: S256", "issuer: https://" + where_domain[where] + "/\n",
                 "client_id: headscale", "require_provider_at_startup: true", "urls: []"):
        assert line in conf, f"{where}: headscale config misses {line}"
    assert "dummy-oidc-secret" not in conf and "client_secret" not in conf, f"{where}: the OIDC secret is in the config file"
    # Keys 0.30 removed make `serve` exit 78.
    for gone in ("grpc_", "auto_update_enabled", "disable_check_updates", "automatically_add_embedded_derp_region", "only_start_if_oidc"):
        assert gone not in conf, f"{where}: headscale config keeps {gone}, removed in 0.30"
    policy = json.loads(c["configs"]["headscale-policy"]["content"])
    assert policy == {"tagOwners": {"tag:bb-machine": []}, "acls": []}, f"{where}: seed {policy}"
    cmd = seed["command"][0].replace("$$", "$")
    # After the first success the seed never opens the live database again (an upgrade migrates it).
    assert cmd.startswith("[ -e /var/lib/headscale/.policy-seeded ] && exit 0\n"), f"{where}: seed command {cmd}"
    assert cmd.rstrip().endswith("touch /var/lib/headscale/.policy-seeded"), f"{where}: seed command {cmd}"
    for part in ("HEADSCALE_LISTEN_ADDR=127.0.0.1:8080 HEADSCALE_OIDC_REQUIRE_PROVIDER_AT_STARTUP=false headscale serve &",
                 "out=$(headscale policy get --force --bypass-server-and-access-database-directly) || exit 1",
                 '[ -n "$out" ] || headscale policy set --force --bypass-server-and-access-database-directly /etc/headscale/seed-policy.json || exit 1'):
        assert part in cmd, f"{where}: seed command misses {part}: {cmd}"
    # Only deploy writes the login client; no Headscale key reaches any bakers service.
    e = s["deploy"]["environment"]
    assert (e["VPN_DOMAIN"], e["VPN_OIDC_CLIENT_SECRET"]) == ("vpn.example.test", "dummy-oidc-secret"), f"{where}: deploy"
    for name in ("php", "cron"):
        assert not any(k.startswith("VPN_") and k != "VPN_VISIBILITY_FILE" for k in s[name].get("environment") or {}), f"{where}: {name} gets VPN env"
    # Only the policy sync gets the API key.
    others = {**c, "services": {n: v for n, v in s.items() if n != "tailnet-sync"}}
    assert "VPN_API_KEY" not in json.dumps(others), f"{where}: a Headscale API key reaches the stack"
    labels = hs["labels"]
    assert labels[f"traefik.http.routers.{router}-vpn.rule"] == "Host(`vpn.example.test`)", where
    assert labels[f"traefik.http.routers.{router}-vpn.tls.certresolver"] == resolver, where
    assert labels[f"traefik.http.services.{router}-vpn.loadbalancer.server.port"] == "8080", where
    previews = s["nginx"]["labels"].get(f"traefik.http.routers.{router}-previews.rule", "")
    assert int(labels[f"traefik.http.routers.{router}-vpn.priority"]) > len(previews), f"{where}: the vpn host loses to the preview wildcard"
    # The hosted Traefik reaches it on traefik_proxy; the self-hosted one sits on internal.
    assert {"internal", *(["traefik_proxy"] if where == "hosted" else [])} == set(hs["networks"]), where

where_domain = {"hosted": "dummy.example.test", "self-hosted": "app.example.test"}
check_vpn(c, "hosted", "dummy-stack", "letsencrypt")

# DDEV's Headscale (.ddev/docker-compose.headscale.yaml) runs the profile's config and seed.
with tempfile.TemporaryDirectory() as d:
    open(f"{d}/web.yaml", "w").write("services:\n  web:\n    image: busybox\n")
    open(f"{d}/vol.yaml", "w").write("volumes:\n  ddev-global-cache:\n    external: false\n")
    r = subprocess.run(["docker", "compose", "-p", "ddevcheck", "-f", ".ddev/docker-compose.headscale.yaml", "-f", f"{d}/web.yaml",
                        "config", "--format", "json"], env=dict(os.environ, DDEV_SITENAME="dummy", DDEV_TLD="example.test", DDEV_APPROOT="/x"),
                       capture_output=True, text=True)
assert r.returncode == 0, r.stderr
dd = json.loads(r.stdout)
ddev_conf = dd["configs"]["headscale"]["content"].replace("https://vpn.dummy.example.test", "https://vpn.example.test")
assert ddev_conf == c["configs"]["headscale"]["content"], "DDEV's Headscale config differs from the vpn profile's"
assert dd["configs"]["headscale-policy"]["content"] == c["configs"]["headscale-policy"]["content"], "DDEV's seed policy differs"
dhs = dd["services"]["headscale"]
assert dhs["image"] == c["services"]["headscale-policy"]["image"], dhs["image"]
seed_lines = [l.strip() for l in c["services"]["headscale-policy"]["command"][0].splitlines()[1:-1]]
ddev_cmd = dhs["command"][0]
assert all(l in ddev_cmd for l in seed_lines) and ddev_cmd.rstrip().endswith("exec headscale serve"), ddev_cmd
web_env = dd["services"]["web"]["environment"]
assert web_env["VPN_DOMAIN"] == "vpn.dummy.example.test" and web_env["VPN_OIDC_CLIENT_SECRET"] == dhs["environment"]["HEADSCALE_OIDC_CLIENT_SECRET"], web_env

toml = open("komodo/bakers.toml").read()
stacks = {m.group(1): m.group(0) for m in re.finditer(r'name = "([^"]+)".*?(?=\n\[\[stack|\Z)', toml, re.S)}
# bakers runs no private network: every workspace brings its own login server.
for name, stack in stacks.items():
    assert "vpn" not in stack.lower() and "headscale" not in stack.lower(), f"{name} runs the vpn profile"

# Self-hosted: the same profile and an overlay of its own, shown verbatim in the docs.
src = "docker/compose"
work = tempfile.mkdtemp()
for f in ("docker-compose.yml", "traefik.yml", "vpn.yml", ".env.example"):
    shutil.copy(f"{src}/{f}", work)
example = open(f"{work}/.env.example").read()
for key in ("VPN_DOMAIN", "VPN_BASE_DOMAIN", "VPN_OIDC_CLIENT_SECRET"):
    assert re.search(rf"^#? ?{key}=", example, re.M), f".env.example does not name {key}"
assert "VPN_API_KEY" not in example, ".env.example hands bakers a Headscale API key"
values = dict(BAKERS_VERSION="1.2.3", DOMAIN="app.example.test", ADMIN_EMAIL="admin@example.test",
    DB_PASSWORD="dummy-pw", DB_ROOT_PASSWORD="dummy-root-pw", HASH_SALT="dummy-salt",
    MAIL_SMTP_DSN="smtp://smtp.example.test:587", MAIL_FROM_ADDRESS="sender@example.test",
    VPN_DOMAIN="vpn.example.test", VPN_OIDC_CLIENT_SECRET="dummy-oidc-secret", VPN_API_KEY="dummy-api-key")
lines = [l for l in example.splitlines() if not re.match(r"^[A-Z_][A-Z0-9_]*=", l) or l.split("=")[0] not in values]
open(f"{work}/.env", "w").write("\n".join(lines + [f"{k}={v}" for k, v in values.items()]) + "\n")
env = {"PATH": os.environ["PATH"], "HOME": os.environ.get("HOME", work)}
cmd = ["docker", "compose", "--project-name", "bakers-operator", "-f", "docker-compose.yml", "-f", "traefik.yml"]
r = subprocess.run(cmd + ["-f", "vpn.yml", "--profile", "vpn", "config", "--format", "json"], cwd=work, env=env, capture_output=True, text=True)
assert r.returncode == 0, r.stderr
own = json.loads(r.stdout)
check_vpn(own, "self-hosted", "bakers", "le")
# Drupal writes the visibility file, the policy sync reads the same one and alone gets the API key.
sync = own["services"]["tailnet-sync"]
mount = lambda name: next(v for v in own["services"][name]["volumes"] if v["source"] == "vpn_state")
for name in ("php", "cron"):
    assert own["services"][name]["environment"]["VPN_VISIBILITY_FILE"] == mount(name)["target"] + "/machine-visibility.json", name
assert sync["environment"] == {"VISIBILITY_FILE": mount("tailnet-sync")["target"] + "/machine-visibility.json",
    "VPN_API_URL": "http://headscale:8080", "VPN_API_KEY": "dummy-api-key", "VPN_DOMAIN": "vpn.example.test"}, sync["environment"]
assert mount("tailnet-sync")["read_only"] and sync["profiles"] == ["vpn"] and not sync.get("ports"), sync
assert sync["build"] == {"context": "https://github.com/bakers-build/bakers-build.git#v1.2.3", "dockerfile": "Dockerfile", "target": "tailnet-sync"}, sync["build"]
r = subprocess.run(cmd + ["config", "--format", "json"], cwd=work, env=env, capture_output=True, text=True)
assert r.returncode == 0, r.stderr
for needle in ("headscale", "VPN_", "3478"):
    assert needle not in r.stdout, f"self-hosted: {needle} renders while the vpn profile is off"
assert open(f"{src}/vpn.yml").read() in open("docs/self-hosting/vpn.md").read(), "docs/self-hosting/vpn.md does not show vpn.yml verbatim"
shutil.rmtree(work)
PYTEST
pass "vpn profile: Headscale behind Traefik with the bakers login, deny-all seed, absent while off"

# The merge gate's e2e overlay: no host port anywhere, the recipe world never runs
# `drush deploy` (it imports config/sync), and the runner is opt-in by profile.
out="$(render docker/e2e/compose.yml --profile e2e)"
echo "$out" | grep -qE '^\s+(ports|published):' && fail "e2e overlay publishes a host port"
for service in install runner mailpit; do
  echo "$out" | grep -q "^  $service:" || fail "e2e overlay renders no $service service"
done
deploy_block="$(echo "$out" | awk '/^  deploy:/{f=1} f && /^  [a-z]/ && !/^  deploy:/{f=0} f')"
echo "$deploy_block" | grep -q 'drush' && fail "e2e overlay still runs drush deploy on the recipe world"
if echo "$out" | grep -E 'DB_PASSWORD|DB_ROOT_PASSWORD|DRUPAL_HASH_SALT' | grep -Ev 'dummy'; then
  fail "e2e overlay: a secret-bearing line rendered without the injected dummy value"
fi
render docker/e2e/compose.yml | grep -q '^  runner:' && fail "e2e runner is active without the e2e profile"
echo "$out" | grep -q '^  docs:' && fail "e2e overlay starts the docs host"
pass "docker/e2e/compose.yml renders the gate stack with no host port"

# Open dynamic client registration is rate-limited: the http-level zone is baked
# into conf.d (Wodby includes conf.d/*.conf in http{}), the server-level extra conf
# applies it to the exact /oauth/register location.
grep -q 'COPY .*docker/nginx/oauth-register-zone.conf /etc/nginx/conf.d/' Dockerfile \
  || fail "Dockerfile does not bake the /oauth/register limit zone into nginx conf.d"
grep -q 'limit_req_zone .*zone=oauth_register:' docker/nginx/oauth-register-zone.conf \
  || fail "oauth-register-zone.conf defines no oauth_register zone"
awk '/location = \/oauth\/register/{f=1} f' docker/nginx/oauth-discovery.conf | grep -q 'limit_req zone=oauth_register' \
  || fail "/oauth/register is not rate-limited in docker/nginx/oauth-discovery.conf"
pass "/oauth/register rate limit wired"

# The docs build reads addon option schemas, shared schemas and included addon docs from bakers-cli/.
docs_stage="$(awk '/^FROM .* AS docs-build/{f=1} f && /^RUN pnpm build/{exit} f' Dockerfile)"
for path in bakers-cli/addons bakers-cli/core/schema; do
  grep -q "^COPY $path /repo/$path\$" <<<"$docs_stage" \
    || fail "docs-build stage misses $path the docs build reads"
done
pass "docs-build stage copies the bakers-cli inputs of the docs build"

# The extra conf must parse in the pinned Wodby nginx (a syntax error is a full outage),
# and the running image refuses the web installer. Skipped without docker or the image.
nginx_image="$(sed -n 's/^FROM \(wodby\/nginx:[^ ]*\).*/\1/p' Dockerfile | head -1)"
if [ -n "$nginx_image" ] && command -v docker >/dev/null \
  && { docker image inspect "$nginx_image" >/dev/null 2>&1 || docker pull -q "$nginx_image" >/dev/null 2>&1; }; then
  nginx_args=(--user root --add-host php:127.0.0.1 -e NGINX_BACKEND_HOST=php -e NGINX_VHOST_PRESET=drupal10
    -e NGINX_SERVER_EXTRA_CONF_FILEPATH=/etc/nginx/oauth-discovery.conf
    -v "$PWD/docker/nginx/oauth-discovery.conf:/etc/nginx/oauth-discovery.conf:ro"
    -v "$PWD/docker/nginx/oauth-register-zone.conf:/etc/nginx/conf.d/oauth-register-zone.conf:ro")
  docker run --rm "${nginx_args[@]}" "$nginx_image" nginx -t >/dev/null 2>&1 \
    && pass "nginx extra conf parses ($nginx_image)" \
    || fail "nginx -t failed for docker/nginx/oauth-discovery.conf + oauth-register-zone.conf"

  nginx_ct="$(docker run -d "${nginx_args[@]}" "$nginx_image")"
  trap 'docker rm -f "$nginx_ct" >/dev/null 2>&1 || true' EXIT
  # Status code of one request from inside the container; php is unreachable, so a
  # path nginx hands to PHP answers 502.
  status_of() {
    docker exec "$nginx_ct" wget -S -O /dev/null "http://127.0.0.1$1" 2>&1 \
      | grep -o 'HTTP/[0-9.]* [0-9]*' | tail -1 | awk '{print $2}'
    true
  }
  for _ in $(seq 1 30); do [ -n "$(status_of /)" ] && break; sleep 1; done
  for path in /core/install.php '/core/install.php?rewrite=ok' /core//install.php /install.php; do
    code="$(status_of "$path")"
    [ "$code" = 404 ] || fail "$path answered ${code:-nothing}, want 404"
  done
  pass "the web installer answers 404 in the baked nginx config"
  # OIDC clients (Headscale) read the discovery document from Drupal, not a static file.
  code="$(status_of /.well-known/openid-configuration)"
  [ "$code" = 502 ] || fail "/.well-known/openid-configuration answered ${code:-nothing}, want 502 (handed to PHP)"
  pass "the OIDC discovery document reaches Drupal"
else
  echo "SKIP: nginx request check (no docker/image)"
fi

# Loading the distributed project configuration must not enable a provider: the transport
# belongs to each machine's own ports entry (~/.bakers/machine.config.js).
node --input-type=module <<'JS'
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';
const path = '.bakers/project.config.js';
assert.doesNotMatch(readFileSync(path, 'utf8'), /^\s*import\s|await import\(/m, 'the project config imports no local file');
const config = (await import(pathToFileURL(path))).default;
assert.equal(config.addons[0], '@bakers-build/addon-ddev');
const ports = config.addons.find((a) => a?.use === '@bakers-build/addon-ports');
assert.ok(ports, 'the project lists its preview services');
assert.equal(ports.with.transport, undefined, 'the committed project must not register a transport');
JS
pass "workspace preview requires explicit machine provider configuration"

# The docs image keeps every host but prod out of the search index.
grep -q '^COPY --chmod=0755 docker/docs/robots-host.sh /docker-entrypoint.d/41-robots-host.sh$' Dockerfile \
  || fail "docs stage does not run docker/docs/robots-host.sh at startup"
robots_dir="$(mktemp -d)"
printf 'User-agent: *\nAllow: /\nSitemap: https://bakers.build/sitemap.xml\n' > "$robots_dir/prod.txt"
cp "$robots_dir/prod.txt" "$robots_dir/robots.txt"
DOCS_DOMAIN=bakers.build ROBOTS_TXT="$robots_dir/robots.txt" sh docker/docs/robots-host.sh \
  && cmp -s "$robots_dir/prod.txt" "$robots_dir/robots.txt" || fail "robots-host.sh changes robots.txt on bakers.build"
DOCS_DOMAIN=docs-develop.dev.bakers.build ROBOTS_TXT="$robots_dir/robots.txt" sh docker/docs/robots-host.sh \
  && [ "$(cat "$robots_dir/robots.txt")" = "$(printf 'User-agent: *\nDisallow: /')" ] || fail "robots-host.sh does not disallow the develop host"
cp "$robots_dir/prod.txt" "$robots_dir/robots.txt"
! env -u DOCS_DOMAIN ROBOTS_TXT="$robots_dir/robots.txt" sh docker/docs/robots-host.sh 2>/dev/null \
  || fail "robots-host.sh runs without DOCS_DOMAIN"
rm -rf "$robots_dir"
pass "docs robots.txt indexes bakers.build only"

pass "compose.sh"
