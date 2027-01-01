#!/bin/sh
# site-wait.sh <command...>: starts the command once the database belongs to this image's version,
# so new code never answers on a database that `site update` has not finished.
set -eu
build=$(cat "${BUILD_ID_FILE:-/var/www/html/.build-id}")
[ -n "$build" ] || { echo "[bakers] this image has no build ID" >&2; exit 1; }
# As a container's first process the shell ignores a stop signal it does not handle.
trap 'exit 143' TERM INT
# The row store_build in site.sh writes.
stored() {
  MYSQL_PWD=$DB_PASSWORD mariadb --skip-ssl --batch --skip-column-names --host="$DB_HOST" --port="${DB_PORT:-3306}" --user="$DB_USER" \
    --execute="SELECT value FROM key_value WHERE collection = 'bakers.deploy' AND name = 'build'" "$DB_NAME" 2>/dev/null || true
}
said=
until [ "$(stored)" = "$build" ]; do
  if [ -z "$said" ]; then
    echo "[bakers] waiting: the database is not updated to this version. Update it with: docker compose run --rm site update"
    said=1
  fi
  sleep 3
done
exec "$@"
