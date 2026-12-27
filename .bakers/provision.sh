#!/usr/bin/env bash
# Fixed host entry point for the host-side provision_up profiles and the docs link; the site
# profiles and the login and preview links are `ddev` commands in .bakers/project.config.js.
#   .bakers/provision.sh <profile>
#   .bakers/provision.sh link <key>
# A `hooks.links` key gets its args as BAKERS_LINK_* variables and prints its URL last.
set -euo pipefail

usage() { echo 'Usage: .bakers/provision.sh <profile> | link <key>' >&2; exit 1; }
if [ "${1:-}" = link ]; then
  [ "$#" = 2 ] || usage
  case "$2" in
    docs)
      # The running docs preview, else a fresh one as provision_up docs-preview builds it.
      bash .bakers/scripts/docs-preview.sh url || {
        bash .bakers/scripts/worktree-deps.sh --all >&2 &&
          bash .bakers/scripts/docs-preview.sh >&2 &&
          bash .bakers/scripts/docs-preview.sh url
      }
      ;;
    storybook) echo http://127.0.0.1:6006/ ;;
    *) echo "Unsupported link: $2" >&2; exit 1 ;;
  esac
  exit
fi
[ "$#" = 1 ] || usage
case "$1" in
  deps)
    bash .bakers/scripts/worktree-deps.sh --all
    ;;
  docs-preview)
    bash .bakers/scripts/worktree-deps.sh --all
    bash .bakers/scripts/docs-preview.sh
    ;;
  conductor-e2e)
    bash .bakers/scripts/worktree-deps.sh --all
    bash .bakers/scripts/ddev-own-project.sh
    ddev provision --provider recipe-test
    bash .bakers/scripts/conductor-e2e.sh
    ;;
  conductor-e2e-stop)
    bash .bakers/scripts/conductor-e2e.sh stop
    ;;
  conductor-e2e-start)
    bash .bakers/scripts/conductor-e2e.sh start
    ;;
  *) echo "Unsupported provision profile: $1" >&2; exit 1 ;;
esac
