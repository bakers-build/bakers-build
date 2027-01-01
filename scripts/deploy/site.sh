#!/bin/sh
# The stack's `site` service: docker compose run --rm site <command>
#   install  (default, on every `docker compose up`) installs bakers.build into a reachable, EMPTY
#            database; leaves an installed one as it is and aborts in every other case.
#   backup   writes a complete dump to the backup mount and keeps the newest BACKUP_KEEP.
#   update   updates an installed bakers.build to this image's version.
# The install drops the database, so it never runs on a database that has any table.
set -eu
DRUSH=${DRUSH:-/var/www/html/vendor/bin/drush}
OAUTH_KEYS=${OAUTH_KEYS:-/var/www/oauth-keys}
BACKUPS=${BACKUPS:-/backups}
BACKUP_KEEP=${BACKUP_KEEP:-5}
BUILD_ID_FILE=${BUILD_ID_FILE:-/var/www/html/.build-id}
export DRUSH_OPTIONS_URI="${DRUSH_OPTIONS_URI:-${DOMAIN:+https://$DOMAIN}}"
count="SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"

say() { echo "[bakers] $*"; }
fail() { echo "[bakers] $*" >&2; exit 1; }
# The log speaks of bakers.build; a step's own output is shown only when that step fails.
# $on_fail, when set, runs before the failure is reported.
step() {
  out=$("$DRUSH" "$@" 2>&1) || { printf '%s\n' "$out" >&2; ${on_fail:-true}; fail "$what failed — see the output above"; }
}
# Best effort: the failure being reported is the step's, not this one's.
uninstall_devel() { "$DRUSH" -y pm:uninstall devel_entity_updates devel >/dev/null 2>&1 || true; }

# The stack's database has no TLS, and drush's --defaults-file hides the image's my.cnf.d opt-out.
query() { "$DRUSH" sql:query --extra=--skip-ssl "$1"; }
# Stderr stays out of the counts; on failure the query runs once more so its error is shown.
unreachable() { query "$1" >&2 2>&1 || true; fail "database unreachable — nothing changed"; }

# The database names the build it belongs to, so a restored dump matches its own version.
# site-wait.sh reads the same row.
store_build() {
  query "REPLACE INTO key_value (collection, name, value) VALUES ('bakers.deploy', 'build', '$1')" >/dev/null \
    || fail "the database did not take the version mark"
}
create_keys() {
  what="creating the sign-in keys"
  mkdir -p "$OAUTH_KEYS"
  [ -f "$OAUTH_KEYS/private.key" ] || step simple-oauth:generate-keys "$OAUTH_KEYS"
}

install_site() {
  if [ "$has_config" = 1 ]; then
    if [ "$stored" = "$build" ]; then
      say "bakers.build is installed and up to date"
    else
      say "bakers.build is installed but not updated to this version; it is not served until this succeeds:"
      say "  docker compose run --rm site update"
    fi
  elif [ "$tables" = 0 ]; then
    [ -n "${ADMIN_EMAIL:-}" ] || fail "empty database: set ADMIN_EMAIL to install bakers.build"
    say "empty database: installing bakers.build"
    what="install"
    # Drush's generated password stays in the hidden output: the administrator signs in by email link.
    step -y site:install --existing-config --account-mail="$ADMIN_EMAIL"
    step -y deploy:hook
    store_build "$build"
    say "bakers.build installed — sign in at https://${DOMAIN:-<DOMAIN>}/user/login with $ADMIN_EMAIL"
  else
    fail "the database has $tables tables but no bakers.build — refusing to install over it"
  fi
  create_keys
}

update_site() {
  say "updating bakers.build"
  what="update"
  store_build updating
  step -y deploy
  # Code-defined entity schema changes are not created by config:import: enable the tool
  # just in time, apply, then re-import config so it is uninstalled again.
  # devel must never stay on a live site, also when one of these fails.
  on_fail=uninstall_devel
  step -y pm:install devel_entity_updates
  step -y devel-entity-updates
  step -y config:import
  on_fail=
  create_keys
  store_build "$build"
  say "bakers.build is up to date"
}

backup_site() {
  case "$BACKUP_KEEP" in ''|0*|*[!0-9]*) fail "BACKUP_KEEP must be a number from 1, not '$BACKUP_KEEP' — no backup made" ;; esac
  # Without the mount the dump would vanish with this container.
  mountpoint -q "$BACKUPS" || fail "$BACKUPS is not a mount — no backup made"
  umask 077
  chmod 700 "$BACKUPS"
  # A killed run leaves its partial file.
  rm -f "$BACKUPS"/bakers-*.partial
  dump="$BACKUPS/bakers-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
  trap 'rm -f "$dump.partial"' EXIT
  say "backing up the database"
  # The last line stands for the dump's exit status, which a pipe hides. Stored run logs are single
  # rows of many MB, above the client's default packet size.
  {
    MYSQL_PWD=$DB_PASSWORD mariadb-dump --skip-ssl --single-transaction --max-allowed-packet=1G \
      --host="$DB_HOST" --port="${DB_PORT:-3306}" --user="$DB_USER" "$DB_NAME" && echo "-- bakers: dump succeeded"
  } | gzip > "$dump.partial" || fail "writing the backup failed — see the output above"
  end=$(gunzip -c "$dump.partial" | tail -n 3)
  case "$end" in
    *"-- Dump completed"*"-- bakers: dump succeeded") ;;
    *) fail "the backup is incomplete — removed" ;;
  esac
  mv "$dump.partial" "$dump"
  say "backup complete: $dump ($(wc -c < "$dump" | tr -d ' ') bytes)"
  # After a failed update the newest dumps hold the half-updated database: keep the one before it.
  if [ "$stored" = updating ]; then
    say "the last update did not finish: older backups are kept"
    return
  fi
  for file in "$BACKUPS"/bakers-*.sql.gz; do echo "$file"; done | sort -r | tail -n +"$((BACKUP_KEEP + 1))" \
    | while read -r file; do rm -f "$file"; say "removed old backup $file"; done
}

command=${1:-install}
case "$command" in install|backup|update) ;; *) fail "unknown command '$command': use install, backup or update" ;; esac
build=$(cat "$BUILD_ID_FILE")
[ -n "$build" ] || fail "this image has no build ID"

tables=$(query "$count" 2>/dev/null) || unreachable "$count"
has_config=$(query "$count AND table_name = 'config'" 2>/dev/null) || unreachable "$count AND table_name = 'config'"
stored=
if [ "$has_config" = 1 ]; then
  stored_query="SELECT value FROM key_value WHERE collection = 'bakers.deploy' AND name = 'build'"
  stored=$(query "$stored_query" 2>/dev/null) || unreachable "$stored_query"
elif [ "$command" != install ]; then
  fail "no bakers.build in the database — $command changed nothing"
fi
"${command}_site"
