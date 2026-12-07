#!/bin/sh
# runtime-sbx: runs once per sandbox, as root, before its first run.
# The claude kit brings neither DDEV nor Node 22 (.bakers/scripts need it).
set -eu
export DEBIAN_FRONTEND=noninteractive
if ! command -v ddev >/dev/null 2>&1; then
  curl -fsSL https://raw.githubusercontent.com/ddev/ddev/main/scripts/install_ddev.sh | bash
fi
if ! node --version 2>/dev/null | grep -q '^v22\.'; then
  curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
  apt-get install -y nodejs
fi
