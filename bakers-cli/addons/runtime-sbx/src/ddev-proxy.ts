import { placeholderOf } from './secrets.js';

/** `NAME=placeholder` per secret: the script's arguments. */
export const ddevProxyArgs = (names: string[]) =>
  names.map((name) => `${name}=${placeholderOf(name)}`);

/**
 * Run in the sandbox (`sh -c` with `ddevProxyArgs`): DDEV's global web environment gets each
 * placeholder, the sandbox's sbx proxy with a NO_PROXY for DDEV-internal traffic, and a CA
 * bundle trusting the proxy, shipped through homeadditions. Idempotent; entries it does not
 * own stay. Writes the YAML itself: `ddev config global --web-environment-add` splits values
 * on commas, which a NO_PROXY list has. Takes effect at the next `ddev start` or `restart`.
 */
export const DDEV_PROXY_SCRIPT = `set -eu
g="$HOME/.ddev"
if [ ! -d "$g" ] && [ -n "\${XDG_CONFIG_HOME:-}" ] && [ -d "$XDG_CONFIG_HOME/ddev" ]; then g="$XDG_CONFIG_HOME/ddev"; fi
d="$g/homeadditions/.bakers-sbx"
mkdir -p "$d"
: > "$d/ca-bundle.pem.new"
for f in /etc/ssl/certs/ca-certificates.crt "\${SSL_CERT_FILE:-}"; do
  if [ -n "$f" ] && [ -r "$f" ]; then cat "$f" >> "$d/ca-bundle.pem.new"; fi
done
# mkcert's root keeps the web container trusting the *.ddev.site certificates.
if command -v mkcert >/dev/null 2>&1; then
  r="$(mkcert -CAROOT 2>/dev/null || true)/rootCA.pem"
  if [ -r "$r" ]; then cat "$r" >> "$d/ca-bundle.pem.new"; fi
fi
mv "$d/ca-bundle.pem.new" "$d/ca-bundle.pem"
ca="/home/$(id -un)/.bakers-sbx/ca-bundle.pem"
set -- "$@" "SSL_CERT_FILE=$ca" "CURL_CA_BUNDLE=$ca" "NODE_EXTRA_CA_CERTS=$ca" "REQUESTS_CA_BUNDLE=$ca"
p="\${HTTPS_PROXY:-\${https_proxy:-}}"
if [ -n "$p" ]; then
  n=localhost,127.0.0.1,::1,db,web,ddev-router,.ddev.site,host.docker.internal,solr,elasticsearch,opensearch,chrome,selenium-chrome,selenium-firefox,mailpit,varnish
  set -- "$@" "HTTP_PROXY=$p" "HTTPS_PROXY=$p" "http_proxy=$p" "https_proxy=$p" "NO_PROXY=$n" "no_proxy=$n"
else
  echo "runtime-sbx: the sandbox has no HTTPS_PROXY; DDEV keeps direct egress" >&2
fi
c="$g/global_config.yaml"
touch "$c"
own=""
for e in "$@"; do own="$own \${e%%=*}"; done
# shortcut: reads only block-style web_environment lists, as ddev writes them.
awk -v own="$own" -v sq="'" -v keep="$c.keep" '
  BEGIN { split(own, a, " "); for (i in a) mine[a[i]] = 1; printf "" > keep }
  /^web_environment:/ { blk = 1; next }
  blk && /^[[:space:]]*-/ {
    e = $0; sub(/^[[:space:]]*-[[:space:]]*/, "", e)
    gsub(/^"|"$/, "", e); gsub("^" sq "|" sq "$", "", e)
    k = e; sub(/=.*/, "", k)
    if (!(k in mine) && e !~ /=bakers-sbx-/) print e > keep
    next
  }
  { blk = 0; print }
' "$c" > "$c.new"
{
  cat "$c.new"
  echo "web_environment:"
  while IFS= read -r e; do printf '  - "%s"\\n' "$e"; done < "$c.keep"
  for e in "$@"; do printf '  - "%s"\\n' "$e"; done
} > "$c.tmp"
mv "$c.tmp" "$c"
rm -f "$c.new" "$c.keep"
`;

/**
 * Run in the sandbox (`sh -c`): DDEV's router listens on every interface of the
 * VM, so `sbx ports --publish` can reach it (sbx forwards to the VM's eth0, the
 * router binds loopback by default). Idempotent, other settings kept; takes
 * effect at the next `ddev start` or `restart`.
 */
export const DDEV_ROUTER_BIND_SCRIPT = `set -eu
g="$HOME/.ddev"
if [ ! -d "$g" ] && [ -n "\${XDG_CONFIG_HOME:-}" ] && [ -d "$XDG_CONFIG_HOME/ddev" ]; then g="$XDG_CONFIG_HOME/ddev"; fi
mkdir -p "$g"
c="$g/global_config.yaml"
touch "$c"
grep -v '^router_bind_all_interfaces:' "$c" > "$c.new" || true
echo 'router_bind_all_interfaces: true' >> "$c.new"
mv "$c.new" "$c"
`;

/**
 * Run in the sandbox (`sh -c` with the workspace as `$1`): a DDEV project there
 * binds its web container's ports on every VM interface, so `sbx ports --publish`
 * reaches web :80 and a tunnel dials it without the router's Host rewrite.
 * `bind_all_interfaces` is a project setting: it goes in an extra config file the
 * clone's git excludes. Idempotent; takes effect at the next `ddev start` or `restart`.
 */
export const DDEV_WEB_BIND_SCRIPT = `set -eu
cd "$1"
[ -f .ddev/config.yaml ] || exit 0
echo 'bind_all_interfaces: true' > .ddev/config.bakers-sbx.yaml
x="$(git rev-parse --git-path info/exclude)"
mkdir -p "$(dirname "$x")"
grep -qxF '/.ddev/config.bakers-sbx.yaml' "$x" 2>/dev/null || echo '/.ddev/config.bakers-sbx.yaml' >> "$x"
`;
