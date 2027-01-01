#!/bin/sh
# Compose files from before the `site` service start this script. Updating here would skip the backup.
echo "[bakers] this version needs its own docker-compose.yml: replace the file, then follow Update in the self-hosting docs — nothing changed" >&2
exit 1
