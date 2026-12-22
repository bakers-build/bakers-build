#!/bin/bash
# Writes DOCKER_SOCK_GID, the group of the Docker socket, into .ddev/.env for
# .ddev/docker-compose.playwright.yaml; other lines of that file stay.
set -euo pipefail
sock=/var/run/docker.sock
if ! gid="$(stat -c %g "$sock" 2>/dev/null || stat -Lf %g "$sock" 2>/dev/null)"; then
  echo "docker-sock-gid: no $sock; drush in DDEV's playwright service will fail" >&2
  gid=0
fi
env=.ddev/.env
umask 077 # The file may hold private settings; the new one replaces it.
{ grep -v '^DOCKER_SOCK_GID=' "$env" 2>/dev/null || true; echo "DOCKER_SOCK_GID=$gid"; } > "$env.tmp"
mv "$env.tmp" "$env"
