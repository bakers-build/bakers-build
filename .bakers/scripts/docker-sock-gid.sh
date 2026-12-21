#!/bin/bash
# Writes DOCKER_SOCK_GID, the group of the Docker socket, into .ddev/.env for
# .ddev/docker-compose.playwright.yaml; other lines of that file stay.
set -euo pipefail
sock=/var/run/docker.sock
gid="$(stat -c %g "$sock" 2>/dev/null || stat -Lf %g "$sock" 2>/dev/null || echo 0)"
env=.ddev/.env
{ grep -v '^DOCKER_SOCK_GID=' "$env" 2>/dev/null || true; echo "DOCKER_SOCK_GID=$gid"; } > "$env.tmp"
mv "$env.tmp" "$env"
