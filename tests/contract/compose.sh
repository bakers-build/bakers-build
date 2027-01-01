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
  RENDER_FORMAT=json "$@" | node -e '
const { services } = JSON.parse(require("node:fs").readFileSync(0, "utf8"))
const flags = ["php", "cron", "site", "install"].filter(name => name in services)
  .map(name => services[name].environment.FEATURE_FLAG_RUN_LOG_STORAGE ?? "unset")
console.log([...new Set(flags)].sort().join(" "))
'
}
[ "$(FEATURE_FLAG_RUN_LOG_STORAGE=1 flag_of render docker-compose.traefik.yml)" = "0" ] \
  || fail "SaaS stack does not pin FEATURE_FLAG_RUN_LOG_STORAGE=0 on php, cron and site"
[ "$(FEATURE_FLAG_RUN_LOG_STORAGE=1 flag_of render docker-compose.traefik.yml --profile install)" = "0" ] \
  || fail "SaaS install service does not pin the run-log flag off"
pass "run-log storage flag is pinned off in SaaS"

# The operator compose file (docker/compose/) is standalone: it renders from its own
# filled .env.example alone, with no ambient environment and no other compose file.
RENDER_FORMAT=json render docker-compose.traefik.yml --profile install > "${TMPDIR:-/tmp}/bakers-base.json"
BASE_JSON="${TMPDIR:-/tmp}/bakers-base.json" node --input-type=module - <<'JSTEST'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { copyFileSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
const read = path => readFileSync(path, 'utf8')
const src = 'docker/compose'
const required = { BAKERS_VERSION: '1.2.3', DOMAIN: 'app.example.test', ADMIN_EMAIL: 'admin@example.test',
  DB_PASSWORD: 'dummy-pw', DB_ROOT_PASSWORD: 'dummy-root-pw', HASH_SALT: 'dummy-salt',
  MAIL_SMTP_DSN: 'smtp://smtp.example.test:587', MAIL_FROM_ADDRESS: 'sender@example.test' }
const example = read(`${src}/.env.example`)
const keyOf = line => line.match(/^([A-Z_][A-Z0-9_]*)=/)?.[1]
const keys = example.split('\n').map(keyOf)
for (const name of Object.keys(required)) assert(keys.includes(name), `missing in .env.example: ${name}`)
const work = mkdtempSync(`${tmpdir()}/bakers-operator-`)
for (const file of ['docker-compose.yml', 'traefik.yml']) copyFileSync(`${src}/${file}`, `${work}/${file}`)

function run(values, args, files = ['docker-compose.yml']) {
  const lines = example.split('\n').filter(line => !(keyOf(line) in values))
  lines.push(...Object.entries(values).map(([key, value]) => `${key}=${value}`))
  writeFileSync(`${work}/.env`, `${lines.join('\n')}\n`)
  return spawnSync('docker', ['compose', '--project-name', 'bakers-operator', ...files.flatMap(file => ['-f', file]), ...args],
    { cwd: work, env: { PATH: process.env.PATH, HOME: process.env.HOME ?? work }, encoding: 'utf8' })
}
function rendered(...args) {
  const result = run(...args)
  assert.equal(result.status, 0, result.stderr)
  return JSON.parse(result.stdout)
}
const json = ['config', '--format', 'json']

const c = rendered(required, ['--profile', 'install', ...json]) // no install profile: renders the same
assert(!JSON.stringify(c).includes('BB_SELF_HOSTED'), 'the operator stack still sets a self-hosted mode switch')
const s = c.services
assert.deepEqual(Object.keys(s).sort(), ['cron', 'db', 'init-perms', 'nginx', 'php', 'site'])
assert.equal(s.php.image, 'ghcr.io/bakers-build/bakers-build/php:1.2.3')
assert.equal(s.nginx.image, 'ghcr.io/bakers-build/bakers-build/nginx:1.2.3')
assert.equal(c.networks.internal.ipam.config[0].subnet, '172.30.42.0/24')
for (const name of ['site', 'php', 'cron']) {
  const e = s[name].environment
  // Empty by default: settings.container.php then trusts any private-network proxy.
  assert.equal(e.TRUSTED_PROXY_SUBNET, '', name)
  assert.equal(e.DRUPAL_HASH_SALT, 'dummy-salt', name)
  assert.equal(e.DOMAIN, 'app.example.test', name)
  assert.equal(e.FEATURE_FLAG_RUN_LOG_STORAGE, '0', name)
  assert(!s[name].ports?.length, name)
}
assert(!s.db.ports?.length, 'db publishes a port')
assert.deepEqual(s.nginx.ports.map(p => [p.host_ip, String(p.published), p.target]), [['127.0.0.1', '8080', 80]])
assert.equal(s.site.environment.ADMIN_EMAIL, 'admin@example.test')
for (const name of ['php', 'cron']) assert.equal(s[name].environment.MAIL_SMTP_DSN, 'smtp://smtp.example.test:587', name)

const base = JSON.parse(read(process.env.BASE_JSON))
const dir = '/var/www/html/scripts/deploy'
/** The mount of /backups by service, as [type, source]. */
const backupsOf = ({ services }) => Object.fromEntries(Object.entries(services).flatMap(([name, service]) =>
  (service.volumes ?? []).filter(({ target }) => target === '/backups').map(({ type, source }) => [name, [type, source]])))
for (const [where, stack] of [['hosted', base], ['self-hosted', c]]) {
  const { site, php, cron, 'init-perms': perms } = stack.services
  // `run --rm site backup` replaces the command only, so the image's own entrypoint still runs first.
  assert.deepEqual(site.entrypoint, ['/docker-entrypoint.sh', `${dir}/site.sh`], where)
  assert.deepEqual(site.command, ['install'], `${where}: \`up\` does more than install`)
  assert.equal(site.environment.BACKUP_KEEP, '5', where)
  // PHP and the scheduled tasks wait for `site update`; php-fpm starts as the image starts it.
  assert.deepEqual(php.command, [`${dir}/site-wait.sh`, 'sudo', '-E', 'php-fpm'], where)
  assert.equal(cron.command[0], `${dir}/site-wait.sh`, where)
  for (const service of [php, cron]) assert.equal(service.depends_on.site.condition, 'service_completed_successfully', where)
  // Dumps hold personal data: only the service that writes them and the one that sets the owner see them.
  assert.deepEqual(backupsOf(stack), { 'init-perms': ['volume', 'backups'], site: ['volume', 'backups'] }, where)
  assert('backups' in stack.volumes, where)
  assert(perms.command.join(' ').includes('chown 1000:1000 /tmpdir /backups'), where)
}
assert.deepEqual(s.cron.command.slice(1), [`${dir}/site-cron.sh`])
const ownDir = rendered({ ...required, BACKUP_DIR: '/srv/bakers-backups', BACKUP_KEEP: '9' }, json)
assert.deepEqual(backupsOf(ownDir), { 'init-perms': ['bind', '/srv/bakers-backups'], site: ['bind', '/srv/bakers-backups'] })
assert.equal(ownDir.services.site.environment.BACKUP_KEEP, '9')
const hostedDir = spawnSync('docker', ['compose', '-f', 'docker-compose.yml', 'config', '--format', 'json'], { encoding: 'utf8', env: { ...process.env,
  DOMAIN: 'dummy.example.test', DRUPAL_HASH_SALT: 'dummy-salt', REGISTRY_IMAGE_PHP: 'dummy/php', REGISTRY_IMAGE_NGINX: 'dummy/nginx', BACKUP_DIR: '/srv/hosted-backups' } })
assert.equal(hostedDir.status, 0, hostedDir.stderr)
assert.deepEqual(backupsOf(JSON.parse(hostedDir.stdout)).site, ['bind', '/srv/hosted-backups'])
for (const name of ['BACKUP_DIR', 'BACKUP_KEEP']) assert(keys.includes(name), `missing in .env.example: ${name}`)
// Komodo shuts down before it starts the new version; `site` is a one-shot service there.
for (const stack of ['bakers-develop', 'bakers-prod']) {
  const block = read('komodo/bakers.toml').split('[[stack]]').find(part => part.includes(`name = "${stack}"\n`))
  assert.match(block, /^destroy_before_deploy = true$/m, stack)
  assert.match(block, /^ignore_services +=\s*\["init-perms", "site"\]$/m, stack)
}
// Written after the source is copied: every build of changed code has an ID of its own.
assert.match(read('Dockerfile'), /^COPY --chown=wodby \. \$\{APP_ROOT\}\n[^]*?^RUN cat \/proc\/sys\/kernel\/random\/uuid > \$\{APP_ROOT\}\/\.build-id$/m)
// Operators read and fill these files; they speak of bakers, not of the framework underneath.
assert(!/drupal|drush/i.test(example), '.env.example names Drupal or Drush')
assert(!/drush/i.test(read(`${src}/docker-compose.yml`)), 'the operator compose file runs drush itself')

for (const [name, value] of [['TRUSTED_PROXY_SUBNET', '172.18.0.0/16'], ['FEATURE_FLAG_RUN_LOG_STORAGE', '1']]) {
  const { services } = rendered({ ...required, [name]: value }, json)
  for (const service of ['php', 'cron', 'site']) assert.equal(services[service].environment[name], value, `${service} ${name}`)
}

for (const name of Object.keys(required)) {
  const r = run({ ...required, [name]: '' }, ['config', '-q'])
  assert.notEqual(r.status, 0, `Missing ${name} was accepted`)
  assert(r.stderr.includes(name), r.stderr)
}

const proxied = rendered(required, json, ['docker-compose.yml', 'traefik.yml']).services
assert.deepEqual([...new Set(proxied.traefik.ports.map(p => String(p.published)))].sort(), ['443', '80'])
assert('internal' in proxied.traefik.networks, 'traefik is not on the internal network')
assert('traefik.http.routers.bakers.rule' in proxied.nginx.labels, 'nginx has no router rule')

for (const [doc, file] of [['docs/self-hosting/server.md', 'docker-compose.yml'], ['docs/self-hosting/server.md', '.env.example'], ['docs/self-hosting/reverse-proxy.md', 'traefik.yml']]) {
  assert(read(doc).includes(read(`${src}/${file}`)), `${doc} does not show ${src}/${file} verbatim`)
}
rmSync(work, { recursive: true })
JSTEST
pass "operator compose file is standalone, trusts a private proxy, requires its inputs and matches the docs"

# The hosted stack, like the operator one: its own host and its own salt. The proxy sits on
# a shared host network, so settings.container.php trusts private peers, not a pinned subnet.
BASE_JSON="${TMPDIR:-/tmp}/bakers-base.json" node --input-type=module - <<'JSTEST'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
const { networks, services } = JSON.parse(readFileSync(process.env.BASE_JSON, 'utf8'))
assert(!networks.internal.ipam?.config?.length, 'the hosted stack pins a subnet that may clash on a shared host')
for (const name of ['site', 'install', 'php', 'cron']) {
  const e = services[name].environment
  assert.equal(e.DOMAIN, 'dummy.example.test', name)
  assert(!('TRUSTED_PROXY_SUBNET' in e), name)
}
for (const [name, service] of Object.entries(services)) {
  assert(!('NGINX_ERROR_LOG_LEVEL' in (service.environment ?? {})), `${name} sets the nginx error log level`)
}
const env = { ...process.env, COMPOSE_PROJECT_NAME: 'bakers-contract', DOMAIN: 'dummy.example.test', STACK_NAME: 'dummy-stack',
  DB_NAME: 'dummy', DB_USER: 'dummy', DB_PASSWORD: 'dummy-pw', DB_ROOT_PASSWORD: 'dummy-root-pw',
  DRUPAL_HASH_SALT: 'dummy-salt',
  REGISTRY_IMAGE_PHP: 'dummy/php:dummy', REGISTRY_IMAGE_NGINX: 'dummy/nginx:dummy' }
for (const name of ['DOMAIN', 'DRUPAL_HASH_SALT']) {
  const r = spawnSync('docker', ['compose', '-f', 'docker-compose.yml', '-f', 'docker-compose.traefik.yml', '--profile', 'install', 'config', '-q'],
    { env: { ...env, [name]: '' }, encoding: 'utf8' })
  assert.notEqual(r.status, 0, `the hosted stack renders without ${name}`)
  assert(r.stderr.includes(name), r.stderr)
}
JSTEST
pass "hosted stack requires DOMAIN and DRUPAL_HASH_SALT, pins no subnet and logs no debug"

# site.sh: `install` fills only a reachable, empty database, `backup` writes one complete dump,
# `update` changes only an installed site. Stubbed clients, no Docker.
node --input-type=module - <<'JSTEST'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { gunzipSync } from 'node:zlib'
const work = mkdtempSync(`${tmpdir()}/bakers-site-`)
const [log, stored, buildFile, backups, bin] = ['calls.log', 'stored', 'build-id', 'backups', 'bin'].map(name => `${work}/${name}`)
mkdirSync(bin)
mkdirSync(backups)
writeFileSync(buildFile, 'build-new\n')
const stub = (name, body) => writeFileSync(`${bin}/${name}`, `#!/bin/sh\n${body}`, { mode: 0o755 })
// The build ID the database stores lives in a file.
stub('drush', `echo "$*" >> "$LOG"
case "$1" in
  sql:query)
    [ "$DB_UP" = 1 ] || { echo "ERROR 2002: Can't connect to server" >&2; exit 1; }
    case "$*" in
      *REPLACE*updating*) echo updating > "$STORED" ;;
      *REPLACE*build-new*) echo build-new > "$STORED" ;;
      *key_value*) cat "$STORED" ;;
      *"'config'"*) echo "$HAS_CONFIG" ;;
      *) echo "$TABLES" ;;
    esac ;;
  *)
    echo "drush output for $*"; echo " [notice] Drupal says $*" >&2
    if [ -n "$FAIL_ON" ]; then case "$*" in *"$FAIL_ON"*) exit 1 ;; esac; fi ;;
esac
`)
stub('mariadb-dump', `echo "mariadb-dump $*" >> "$LOG"
[ "$MYSQL_PWD" = s3cret-pw ] || { echo "Access denied" >&2; exit 2; }
echo "CREATE TABLE seeded;"
case "$DUMP" in
  error) echo "-- Dump completed on 2027-01-01"; echo "Got error: 2013: Lost connection" >&2; exit 3 ;;
  cut) ;;
  *) echo "-- Dump completed on 2027-01-01" ;;
esac
`)
stub('mountpoint', '[ "$MOUNTED" = 1 ]\n')
function run(command, dbUp, tables, hasConfig, { admin = 'admin@example.test', failOn = '', vpn = '', build = 'build-old', dump = '', mounted = '1', keep = '', path = bin } = {}) {
  writeFileSync(log, '')
  writeFileSync(stored, build && `${build}\n`)
  const r = spawnSync('sh', ['scripts/deploy/site.sh', ...command ? [command] : []], { encoding: 'utf8', env: {
    PATH: `${path}:${bin}:${process.env.PATH}`, DRUSH: `${bin}/drush`, LOG: log, STORED: stored, OAUTH_KEYS: `${work}/keys`, BUILD_ID_FILE: buildFile, BACKUPS: backups,
    DB_UP: dbUp, TABLES: tables, HAS_CONFIG: hasConfig, DB_HOST: 'db', DB_USER: 'bakers', DB_PASSWORD: 's3cret-pw', DB_NAME: 'bakers', ...keep && { BACKUP_KEEP: keep },
    ADMIN_EMAIL: admin, DOMAIN: 'app.example.test', FAIL_ON: failOn, VPN_DOMAIN: vpn, DUMP: dump, MOUNTED: mounted } })
  const out = r.stdout + r.stderr
  const calls = readFileSync(log, 'utf8')
  assert(!(out + calls).includes('s3cret-pw'), 'the password is in an argument or in the output')
  if (r.status === 0) {
    // Every line, an empty one included, carries the prefix.
    assert(!/^(?!\[bakers\] )[^]/m.test(out), out)
    assert(!/drush|drupal/i.test(out), out)
  }
  return { ...r, out, calls, build: readFileSync(stored, 'utf8').trim() }
}
const changes = calls => calls.split('\n').filter(line => line && !line.startsWith('sql:query') && !line.startsWith('simple-oauth:')).join('\n')

// install, also what a plain `up` runs.
for (const command of ['', 'install']) {
  let r = run(command, '0', '0', '0')
  assert(r.status !== 0 && !changes(r.calls), r.out + r.calls)
  assert(r.stderr.includes("ERROR 2002: Can't connect to server"), 'an unreachable database shows why')
  r = run(command, '1', '0', '0', { build: '' })
  assert.equal(r.status, 0, r.stderr)
  // drush hands the client a --defaults-file, so the image's my.cnf.d TLS opt-out never applies.
  const queries = r.calls.split('\n').filter(line => line.startsWith('sql:query'))
  assert(queries.length && queries.every(line => line.includes('--extra=--skip-ssl')), r.calls)
  assert(r.calls.includes('site:install --existing-config --account-mail=admin@example.test\n'), r.calls)
  assert(r.stdout.includes('admin@example.test') && !r.stdout.includes('account-pass'), r.stdout)
  assert.equal(r.build, 'build-new', 'an installed database does not belong to its version')
  assert(!r.calls.includes('mariadb-dump'), 'the first install makes a dump')
  r = run(command, '1', '0', '0', { build: '', failOn: 'site:install' })
  assert(r.status !== 0 && r.build === '', r.out)
  r = run(command, '1', '0', '0', { admin: '' })
  assert(r.status !== 0 && !r.calls.includes('site:install'), r.calls)
  r = run(command, '1', '3', '0')
  assert(r.status !== 0 && !changes(r.calls), r.calls)
  // An installed site: nothing changes, and a pending update is named.
  for (const build of ['', 'build-old', 'updating', 'build-new']) {
    r = run(command, '1', '57', '1', { build })
    assert.equal(r.status, 0, r.stderr)
    assert.equal(changes(r.calls), '')
    assert.equal(r.build, build)
    assert.equal(r.stdout.includes('docker compose run --rm site update'), build !== 'build-new', r.stdout)
  }
}

// update
let r = run('update', '1', '57', '1')
assert.equal(r.status, 0, r.stderr)
assert(r.calls.includes('-y deploy') && !r.calls.includes('site:install') && !r.calls.includes('pm:uninstall'), r.calls)
assert(r.calls.indexOf('updating') < r.calls.indexOf('-y deploy'), 'the database is not marked before its first change')
assert.equal(r.build, 'build-new')
r = run('update', '1', '57', '1', { failOn: '-y deploy' })
assert(r.status !== 0 && r.stderr.includes('drush output for -y deploy') && r.stderr.includes('[bakers] '), r.out)
assert.equal(r.build, 'updating')
// A failure while the development module is on still takes it off again.
for (const step of ['-y devel-entity-updates', '-y config:import']) {
  r = run('update', '1', '57', '1', { failOn: step })
  assert.notEqual(r.status, 0, `${step}: ${r.out}`)
  assert.equal(r.calls.trimEnd().split('\n').at(-1), '-y pm:uninstall devel_entity_updates devel', `${step}: ${r.calls}`)
}
for (const state of [['0', '57', '1'], ['1', '0', '0'], ['1', '3', '0']]) {
  r = run('update', ...state)
  assert(r.status !== 0 && !changes(r.calls) && r.build === 'build-old', r.out + r.calls)
}
// No private network login client is written, even on a stack that still sets VPN_DOMAIN.
for (const args of [['update', '1', '57', '1'], ['install', '1', '0', '0']]) {
  r = run(...args, { vpn: 'vpn.example.test' })
  assert(r.status === 0 && !r.calls.includes('vpn'), r.calls)
}
r = run('upgrade', '1', '57', '1')
assert(r.status !== 0 && r.stderr.includes('install, backup or update') && !r.calls, r.out)

// backup
const dumps = () => readdirSync(backups).sort()
const reset = (...names) => { rmSync(backups, { recursive: true, force: true }); mkdirSync(backups); for (const name of names) writeFileSync(`${backups}/${name}`, 'old') }
const old = [1, 2, 3, 4, 5].map(day => `bakers-2026120${day}T000000Z.sql.gz`)
chmodSync(backups, 0o755)
r = run('backup', '1', '57', '1')
assert.equal(r.status, 0, r.stderr)
assert.equal(dumps().length, 1)
const [name] = dumps()
assert.match(name, /^bakers-\d{8}T\d{6}Z\.sql\.gz$/)
assert(gunzipSync(readFileSync(`${backups}/${name}`)).includes('CREATE TABLE seeded;'))
assert(r.stdout.includes(`${backups}/${name}`) && r.stdout.includes(`${statSync(`${backups}/${name}`).size} bytes`), r.stdout)
assert.equal(statSync(backups).mode & 0o777, 0o700)
assert.equal(statSync(`${backups}/${name}`).mode & 0o777, 0o600)
assert(r.calls.includes('--single-transaction') && !changes(r.calls).replace(/^mariadb-dump.*$/m, ''), r.calls)
assert.equal(r.build, 'build-old')

// A write error: gzip stands in for a full disk.
const full = `${work}/full`
mkdirSync(full)
writeFileSync(`${full}/gzip`, '#!/bin/sh\nhead -c 5\necho "gzip: No space left on device" >&2\nexit 1\n', { mode: 0o755 })
for (const [options, reason] of [
  [{ dump: 'error' }, 'Lost connection'], [{ dump: 'cut' }, 'incomplete'],
  [{ path: full }, 'No space left on device'], [{ mounted: '0' }, 'not a mount'], [{ keep: '0' }, 'BACKUP_KEEP'], [{ keep: 'all' }, 'BACKUP_KEEP'],
]) {
  reset(...old, 'bakers-20261206T000000Z.sql.gz')
  r = run('backup', '1', '57', '1', options)
  assert.notEqual(r.status, 0, `${reason}: ${r.out}`)
  assert(r.stderr.includes(reason), `${reason}: ${r.stderr}`)
  assert(r.stderr.includes('[bakers] '), r.stderr)
  assert.deepEqual(dumps(), [...old, 'bakers-20261206T000000Z.sql.gz'], `${reason}: a failed dump leaves a file or removes one`)
}
for (const state of [['0', '57', '1'], ['1', '0', '0']]) {
  reset()
  r = run('backup', ...state)
  assert(r.status !== 0 && !dumps().length, r.out)
}
// The newest five stay; other files and a killed run's leftover are no dumps.
reset(...old, 'notes.txt', 'bakers-20261206T000000Z.sql.gz.partial')
r = run('backup', '1', '57', '1')
assert.equal(r.status, 0, r.stderr)
assert.equal(dumps().length, 6)
assert(!existsSync(`${backups}/${old[0]}`) && existsSync(`${backups}/${old[1]}`) && existsSync(`${backups}/notes.txt`), dumps().join())
reset(...old)
r = run('backup', '1', '57', '1', { keep: '2' })
assert.equal(dumps().length, 2)
assert(existsSync(`${backups}/${old[4]}`), dumps().join())
// After a failed update the dump made before it must survive every retry.
reset(...old)
r = run('backup', '1', '57', '1', { build: 'updating' })
assert.equal(r.status, 0, r.stderr)
assert.equal(dumps().length, 6)

// The image with a compose file from before this service: stop before any change.
writeFileSync(log, '')
r = spawnSync('sh', ['scripts/deploy/site-deploy.sh'], { encoding: 'utf8', env: { PATH: process.env.PATH, DRUSH: `${bin}/drush`, LOG: log } })
assert(r.status !== 0 && r.stderr.includes('docker-compose.yml') && !readFileSync(log, 'utf8'), r.stderr)
rmSync(work, { recursive: true })
JSTEST
pass "site.sh installs only an empty database, dumps completely or not at all, and updates only an installed site"

# site-wait.sh starts its command only on a database of the image's own version.
node --input-type=module - <<'JSTEST'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
function wait(answers, build = 'build-new\n') {
  const work = mkdtempSync(`${tmpdir()}/bakers-wait-`)
  // Each query takes the next answer; the last one stays.
  writeFileSync(`${work}/mariadb`, `#!/bin/sh
echo "$*" >> "$WORK/calls"
answer=$(head -n 1 "$WORK/answers")
[ "$(wc -l < "$WORK/answers")" = 1 ] || sed -i 1d "$WORK/answers"
[ "$answer" != down ] || { echo "ERROR 2002: Can't connect" >&2; exit 1; }
echo "$answer"
`, { mode: 0o755 })
  // The fifth pause stops a wait that would go on, as `docker compose down` does.
  writeFileSync(`${work}/sleep`, '#!/bin/sh\n[ "$(wc -l < "$WORK/calls")" -lt 5 ] || kill -TERM "$PPID"\n', { mode: 0o755 })
  writeFileSync(`${work}/calls`, '')
  writeFileSync(`${work}/answers`, answers.map(answer => `${answer}\n`).join(''))
  writeFileSync(`${work}/build-id`, build)
  const r = spawnSync('sh', ['scripts/deploy/site-wait.sh', 'sh', '-c', 'echo "started $*"', 'x', 'a b'], { encoding: 'utf8', timeout: 20000,
    env: { PATH: `${work}:${process.env.PATH}`, WORK: work, BUILD_ID_FILE: `${work}/build-id`, DB_HOST: 'db', DB_USER: 'bakers', DB_PASSWORD: 's3cret-pw', DB_NAME: 'bakers' } })
  const calls = readFileSync(`${work}/calls`, 'utf8')
  rmSync(work, { recursive: true })
  assert(!(calls + r.stdout + r.stderr).includes('s3cret-pw'), 'the password is in an argument or in the output')
  return { ...r, queries: calls.trimEnd().split('\n').length }
}
let r = wait(['build-new'])
assert.equal(r.status, 0, r.stderr)
assert.equal(r.stdout, 'started a b\n')
for (const answer of ['build-old', 'updating', 'down', '']) {
  r = wait([answer])
  assert(r.status === 143 && !r.stdout.includes('started') && r.queries === 5, `${answer}: ${JSON.stringify(r)}`)
  assert.equal(r.stdout.split('docker compose run --rm site update').length, 2, `${answer}: the command is not named exactly once`)
}
r = wait(['down', 'build-old', 'updating', 'build-new'])
assert(r.status === 0 && r.queries === 4 && r.stdout.endsWith('started a b\n'), JSON.stringify(r))
// An image without its ID never matches an empty answer.
r = wait([''], '')
assert(r.status === 1 && !r.stdout.includes('started'), r.stdout)
JSTEST
pass "site-wait.sh holds its command until the database was updated"

# Every stack uses the same Traefik overlay; a second ingress overlay is drift. The preview
# overlay only adds the preview routes on top of it.
overlays="$(ls docker-compose.*.yml | tr '\n' ' ')"
[ "$overlays" = "docker-compose.previews.yml docker-compose.traefik.yml " ] \
  || fail "expected docker-compose.traefik.yml as the only ingress overlay (plus the preview routes), found: $overlays"
[ "$(grep -oE 'docker-compose\.[a-z]+\.yml' komodo/bakers.toml | grep -vE '^docker-compose.previews.yml$' | sort -u)" = "docker-compose.traefik.yml" ] \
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
done

# Only develop and prod serve the docs; every other stack leaves the profile off.
for stack in bakers-develop bakers-prod; do
  # grep without -q reads to the end: under pipefail, an early exit can SIGPIPE sed and fail.
  sed -n "/^name = \"$stack\"\$/,/^\[\[stack/p" komodo/bakers.toml \
    | grep -E '^COMPOSE_PROFILES=docs(,previews)?$' >/dev/null || fail "komodo/bakers.toml: $stack does not enable the docs profile"
done
[ "$(grep -cE '^COMPOSE_PROFILES=docs(,previews)?$' komodo/bakers.toml)" = 2 ] \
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
PLAIN_JSON="${TMPDIR:-/tmp}/bakers-plain.json" PREVIEWS_JSON="${TMPDIR:-/tmp}/bakers-previews.json" node --input-type=module - <<'JSTEST'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { copyFileSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
const read = path => readFileSync(path, 'utf8')
const plain = JSON.parse(read(process.env.PLAIN_JSON)).services
assert(!('frps' in plain), 'frps runs without the previews profile')
assert(!Object.keys(plain.nginx.labels ?? {}).some(label => label.includes('previews')), 'a preview router renders without the overlay')

/** What the hosted and the self-hosted stack share: the frps service and the PREVIEW_* values of the app containers. */
function checkStack({ services, configs }, where) {
  const { frps } = services
  const conf = configs.frps.content
  assert.equal(frps.image, 'fatedier/frps:v0.72.1', where)
  assert(frps.profiles.includes('previews'), where)
  assert(!frps.ports?.length, `${where}: frps publishes a port`)
  for (const line of ['bindPort = 7000', 'vhostHTTPPort = 8080', 'subDomainHost = "preview.example.test"',
    'allowPorts = [{ single = 1 }]', 'addr = "nginx:80"',
    'path = "/_preview/frps/dummy-plugin-secret"', 'ops = ["Login", "NewProxy", "CloseProxy"]']) {
    assert(conf.includes(line), `${where}: frps config misses ${line}`)
  }
  for (const banned of ['webServer', 'vhostHTTPSPort', 'auth.token', 'tcpmuxHTTPConnectPort', 'kcpBindPort', 'quicBindPort']) {
    assert(!conf.includes(banned), `${where}: frps config sets ${banned}`)
  }
  for (const name of ['site', 'php', 'cron']) {
    const e = services[name].environment
    assert.equal(e.PREVIEW_DOMAIN, 'preview.example.test', `${where}: ${name}`)
    assert.deepEqual([e.PREVIEW_APP_URL, e.PREVIEW_ROUTE_LIMIT, e.PREVIEW_BANDWIDTH], ['https://app.example.test', '5', '1MB'], `${where}: ${name}`)
  }
}
// `docker compose config` keeps the `$$` escape; the container gets a single `$`.
const labelsOf = service => Object.fromEntries(Object.entries(service.labels).map(([key, value]) => [key, value.replaceAll('$$', () => '$')]))

const hosted = JSON.parse(read(process.env.PREVIEWS_JSON))
checkStack(hosted, 'hosted')
for (const name of ['site', 'php', 'cron']) assert.equal(hosted.services[name].environment.PREVIEW_PLUGIN_SECRET, 'dummy-plugin-secret', name)
let labels = labelsOf(hosted.services.nginx)
const r = 'traefik.http.routers.dummy-stack'
assert.equal(labels[`${r}-previews.rule`], 'HostRegexp(`^[a-z0-9-]+\\.preview.example.test$`)')
assert.equal(labels[`${r}-frp.rule`], 'Host(`frp.preview.example.test`)')
assert(Number(labels[`${r}-frp.priority`]) > labels[`${r}-previews.rule`].length, 'the frp host loses to the wildcard')
assert.equal(labels['traefik.http.services.dummy-stack-previews.loadbalancer.server.port'], '8081')
assert.equal(labels['traefik.http.services.dummy-stack-frp.loadbalancer.server.port'], '8082')
assert.equal(labels[`${r}.service`], 'dummy-stack', 'the app router does not name its service')
for (const name of ['previews', 'frp']) {
  assert.equal(labels[`${r}-${name}.tls.certresolver`], 'letsencrypt-dns', name)
  assert.equal(labels[`${r}-${name}.tls.domains[0].main`], 'preview.example.test', name)
  assert.equal(labels[`${r}-${name}.tls.domains[0].sans`], '*.preview.example.test', name)
}

const conf = read('docker/nginx/previews.conf')
for (const needle of ['listen 8081;', 'listen 8082;', 'auth_request /_bakers_gate;', 'error_page 401 = @gate_redirect;',
  'proxy_set_header Authorization "";', 'proxy_set_header Cookie $gate_cookie;',
  // Relative gate redirects: else nginx sends http://host:8081/ behind TLS.
  'absolute_redirect off;',
  'proxy_hide_header X-Robots-Tag;', 'add_header X-Robots-Tag "noindex, nofollow" always;',
  'location = /~!frp', 'resolver 127.0.0.11']) {
  assert(conf.includes(needle), `previews.conf misses ${needle}`)
}
assert(read('Dockerfile').includes('COPY --chown=root docker/nginx/previews.conf /etc/nginx/conf.d/previews.conf'), 'the image misses previews.conf')

for (const [stack, name] of read('komodo/bakers.toml').matchAll(/name = "([^"]+)".*?(?=\n\[\[stack|$)/gs)) {
  if (!['bakers-prod', 'bakers-develop'].includes(name)) {
    assert(!stack.includes('previews'), `${name} runs previews`)
    continue
  }
  assert(stack.includes('COMPOSE_PROFILES=docs,previews') && stack.includes('docker-compose.previews.yml'), name)
  const domain = stack.match(/^PREVIEW_DOMAIN=(\S+)$/m)[1]
  assert(domain !== 'bakers.build' && !domain.endsWith('.bakers.build'), `${name}: preview zone ${domain} is inside bakers.build`)
  assert(stack.includes('PREVIEW_PLUGIN_SECRET=[['), `${name}: the plugin secret is not a Komodo variable`)
}

// Self-hosted: the same frps under the profile, and a Traefik overlay with a DNS-01 wildcard.
const src = 'docker/compose'
const work = mkdtempSync(`${tmpdir()}/bakers-operator-`)
for (const file of ['docker-compose.yml', 'traefik.yml', 'previews.yml']) copyFileSync(`${src}/${file}`, `${work}/${file}`)
const example = read(`${src}/.env.example`)
const values = { BAKERS_VERSION: '1.2.3', DOMAIN: 'app.example.test', ADMIN_EMAIL: 'admin@example.test',
  DB_PASSWORD: 'dummy-pw', DB_ROOT_PASSWORD: 'dummy-root-pw', HASH_SALT: 'dummy-salt',
  MAIL_SMTP_DSN: 'smtp://smtp.example.test:587', MAIL_FROM_ADDRESS: 'sender@example.test',
  PREVIEW_DOMAIN: 'preview.example.test', PREVIEW_PLUGIN_SECRET: 'dummy-plugin-secret',
  PREVIEW_DNS_PROVIDER: 'cloudflare', PREVIEW_APP_URL: 'https://app.example.test', PREVIEW_ROUTE_LIMIT: '5',
  PREVIEW_BANDWIDTH: '1MB' }
for (const key of Object.keys(values).filter(name => name.startsWith('PREVIEW_'))) {
  assert(new RegExp(`^#? ?${key}=`, 'm').test(example), `.env.example does not name ${key}`)
}
const lines = example.split('\n').filter(line => !(line.match(/^([A-Z_][A-Z0-9_]*)=/)?.[1] in values))
writeFileSync(`${work}/.env`, `${[...lines, ...Object.entries(values).map(([key, value]) => `${key}=${value}`)].join('\n')}\n`)
function rendered(...args) {
  const result = spawnSync('docker', ['compose', '--project-name', 'bakers-operator', '-f', 'docker-compose.yml', '-f', 'traefik.yml', ...args, 'config', '--format', 'json'],
    { cwd: work, env: { PATH: process.env.PATH, HOME: process.env.HOME ?? work }, encoding: 'utf8' })
  assert.equal(result.status, 0, result.stderr)
  return JSON.parse(result.stdout)
}
const own = rendered('-f', 'previews.yml', '--profile', 'previews')
checkStack(own, 'self-hosted')
labels = labelsOf(own.services.nginx)
assert.equal(labels['traefik.http.routers.bakers-previews.rule'], 'HostRegexp(`^[a-z0-9-]+\\.preview.example.test$`)')
assert.equal(labels['traefik.http.routers.bakers-frp.rule'], 'Host(`frp.preview.example.test`)')
assert.equal(labels['traefik.http.routers.bakers-previews.tls.certresolver'], 'dns')
assert.equal(labels['traefik.http.routers.bakers-previews.tls.domains[0].sans'], '*.preview.example.test')
const { command } = own.services.traefik
assert(command.includes('--certificatesresolvers.dns.acme.dnschallenge.provider=cloudflare'), command.join(' '))
assert(rendered().services.traefik.command.every(flag => command.includes(flag)), 'previews.yml drops a Traefik flag of traefik.yml')
assert(read('docs/self-hosting/previews.md').includes(read(`${src}/previews.yml`)), 'docs/self-hosting/previews.md does not show previews.yml verbatim')
rmSync(work, { recursive: true })
JSTEST
pass "previews profile: frps http-only behind the nginx gate, wildcard routes, prod on its own zone"

# bakers ships no Headscale: a workspace brings its own. No stack renders one or a part of it, and
# the `vpn` profile adds nothing, even with the variables of the removed one set.
shipped="$(git ls-files -co --exclude-standard -- 'docker-compose*.yml' docker komodo Dockerfile scripts/deploy)"
for f in $shipped; do
  [ ! -f "$f" ] || ! grep -niE 'headscale|vpn|tailnet' "$f" || fail "$f names a private network part"
done
own_work="$(mktemp -d)"
cp docker/compose/docker-compose.yml docker/compose/traefik.yml "$own_work"
# The example leaves the required values empty; BACKUP_DIR is optional and takes a path only.
sed -E '/^BACKUP_DIR=/!s/^([A-Z_]+)=$/\1=dummy/' docker/compose/.env.example > "$own_work/.env"
self_hosted() {
  docker compose --project-directory "$own_work" -p bakers-operator -f "$own_work/docker-compose.yml" -f "$own_work/traefik.yml" "$@" config
}
(
  export VPN_DOMAIN=vpn.example.test VPN_BASE_DOMAIN=vpn.internal VPN_OIDC_CLIENT_SECRET=dummy VPN_API_KEY=dummy VPN_VISIBILITY_FILE=/dummy
  for stack in "render docker-compose.traefik.yml" self_hosted; do
    off="$($stack)" || fail "$stack does not render"
    on="$($stack --profile vpn)" || fail "$stack --profile vpn does not render"
    [ "$on" = "$off" ] || fail "$stack: the vpn profile adds something"
    ! grep -niE 'headscale|vpn|tailnet|3478' <<<"$on" || fail "$stack renders a private network part"
  done
)
rm -rf "$own_work"
pass "no shipped stack, overlay, image stage or variable of a private network"

# The merge gate's e2e overlay: no host port anywhere, the recipe world never runs
# `site.sh` (it imports config/sync), and the runner is opt-in by profile.
out="$(render docker/e2e/compose.yml --profile e2e)"
echo "$out" | grep -qE '^\s+(ports|published):' && fail "e2e overlay publishes a host port"
for service in install runner mailpit; do
  echo "$out" | grep -q "^  $service:" || fail "e2e overlay renders no $service service"
done
RENDER_FORMAT=json render docker/e2e/compose.yml --profile e2e | node -e '
const { services: { site, php } } = JSON.parse(require("node:fs").readFileSync(0, "utf8"))
if (site.entrypoint.join() !== "true") throw new Error("the e2e overlay runs site.sh on the recipe world")
if (/site-wait/.test(php.command)) throw new Error("php waits for an update the recipe world never gets")
' || fail "e2e overlay"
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
  # path nginx hands to PHP answers with the update page.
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
  [ "$code" = 503 ] || fail "/.well-known/openid-configuration answered ${code:-nothing}, want 503 (handed to PHP)"
  pass "the OIDC discovery document reaches Drupal"
  # While PHP waits for the update, every method gets the page that reloads itself.
  for method in GET POST PATCH; do
    answer="$(docker exec "$nginx_ct" curl -si -X "$method" http://127.0.0.1/user/login | tr -d '\r')"
    for want in '^HTTP/1.1 503 ' '^Retry-After: [0-9]' '^Cache-Control: no-store' '^Content-Type: text/html' 'http-equiv="refresh"' 'being updated'; do
      grep -qi "$want" <<<"$answer" || fail "$method /user/login without PHP misses '$want': $answer"
    done
  done
  pass "without PHP nginx answers 503 with the update page for every method"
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
