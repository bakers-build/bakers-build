#!/usr/bin/env bash
# Fixed host entry point for the project's provision_up profiles and provision_exec keys.
#   .bakers/provision.sh <profile>
#   .bakers/provision.sh exec <key> [-- <argv…>]
#   .bakers/provision.sh link <key>
# Each key runs one fixed command in the DDEV web container, except `down` on the host; keys with
# `args: true` pass only arguments that match the safe pattern below, never one starting with `-`.
# A `hooks.links` key gets its args as BAKERS_LINK_* variables and prints its URL last.
set -euo pipefail

usage() { echo 'Usage: .bakers/provision.sh <profile> | exec <key> [-- <argv…>] | link <key>' >&2; exit 1; }
safe() {
  local arg
  for arg in "$@"; do
    [[ "$arg" =~ ^[A-Za-z0-9_][A-Za-z0-9_./:@%=+,-]*$ ]] || { echo "Refused argument: $arg" >&2; exit 1; }
  done
}
web() {
  bash .bakers/scripts/ddev-own-project.sh
  exec ddev exec --raw -- "$@"
}
# This worktree's site URL, starting a stopped site first.
site_url() {
  (ddev describe -j 2>/dev/null || true) | node --input-type=module -e '
import { readFileSync } from "node:fs";
try {
  const raw = JSON.parse(readFileSync(0, "utf8").trim().split("\n").pop()).raw ?? {};
  if (raw.status === "running" && raw.primary_url) console.log(raw.primary_url);
} catch {}
'
}
base() { site_url | grep . || { ddev start >&2 && site_url | grep .; }; }
if [ "${1:-}" = link ]; then
  [ "$#" = 2 ] || usage
  case "$2" in
    login)
      # BAKERS_LINK_USER a persona, BAKERS_LINK_PATH an optional path on the site.
      [[ "${BAKERS_LINK_USER:-}" =~ ^[a-z][a-z0-9-]*$ && "${BAKERS_LINK_PATH:-/}" == /* ]] || usage
      bash .bakers/scripts/ddev-own-project.sh
      uri="$(base)"
      web drush uli --name "$BAKERS_LINK_USER" --uri "$uri" ${BAKERS_LINK_PATH:+"$BAKERS_LINK_PATH"}
      ;;
    preview)
      bash .bakers/scripts/ddev-own-project.sh
      base
      ;;
    docs)
      # The running docs preview, else a fresh one as provision_up docs-preview builds it.
      bash .bakers/scripts/docs-preview.sh url || {
        bash .bakers/scripts/worktree-deps.sh --all >&2 &&
          bash .bakers/scripts/docs-preview.sh >&2 &&
          bash .bakers/scripts/docs-preview.sh url
      }
      ;;
    *) echo "Unsupported link: $2" >&2; exit 1 ;;
  esac
  exit
fi
if [ "${1:-}" = exec ]; then
  [ "$#" -ge 2 ] || usage
  key="$2"; shift 2
  if [ "$#" -gt 0 ]; then [ "$1" = -- ] || usage; shift; fi
  case "$key" in
    phpcs|phpmd|phpstan)
      [ "$#" = 0 ] || usage
      web ".ddev/commands/web/$key"
      ;;
    phpunit|phpunit-mariadb)
      # <test path>…: explicit paths, never --filter or --group (they can pass on no tests).
      [ "$#" -ge 1 ] || usage
      safe "$@"
      if [ "$key" = phpunit-mariadb ]; then
        web env SIMPLETEST_DB=mysql://db:db@db/db ./vendor/bin/phpunit --configuration=phpunit.xml "$@"
      else
        web ./vendor/bin/phpunit --configuration=phpunit.xml "$@"
      fi
      ;;
    paratest)
      # <suite> or one <path>: a value with a slash is a path.
      [ "$#" = 1 ] || usage
      safe "$1"
      if [[ "$1" == */* ]]; then
        web ./vendor/bin/paratest --configuration=phpunit.xml --processes 4 "$1"
      else
        web ./vendor/bin/paratest --configuration=phpunit.xml --processes 4 --testsuite "$1"
      fi
      ;;
    uli)
      # <persona> [<uri>]
      [ "$#" -ge 1 ] && [ "$#" -le 2 ] || usage
      safe "$@"
      web drush uli --name "$1" ${2:+--uri "$2"}
      ;;
    playwright)
      # <spec path>…, relative to tests/playwright
      safe "$@"
      web bash -c 'cd tests/playwright && npm test -- "$@"' playwright "$@"
      ;;
    playwright-cli)
      [ "$#" -ge 1 ] || usage
      safe "$@"
      web playwright-cli "$@"
      ;;
    designbook)
      # Designbook's Storybook daemon, story check and browser captures in the web container, with
      # the image's Chromium (.ddev/web-build/Dockerfile.playwright):
      #   start | stop | status | check <story-id>
      #   session <persona>   (signs the persona in; designbook.config.yml `sessions:` names the file)
      #   save <revision> <target> <state> <prelude|none>
      #   capture-image <revision> <target> <view> <subject> <state> <width> <prelude|none> [<selector>]
      #   capture-file <revision> <path> <target>
      # <revision> is <id>/<rev> under designbook/references, <prelude> a file in designbook/preludes,
      # the PNG <view>--<subject>--<state>.png. A <target> is a story id, or <session>@<path>: a
      # Drupal path rendered at http://localhost in this container and observed as that session
      # (`anonymous` signs nobody in); `storybook@<path>` is a Storybook file.
      #   build   (storybook build into the theme's storybook-static/)
      # Every other command passes through to the Designbook CLI in the container, cwd the theme
      # (`intake`, `plan`, `reference import|inspect|publish|…`, `compare-images`, …). A flag is
      # `--name` (no `=value`, no `--config*`); a value never starts with `-`, `/` or `@` and has no
      # `..` segment, so paths stay theme-relative. Translated: `--reference <id>/<rev>` to the
      # revision directory, `--owner <path>` to its absolute path, `--need`/`--scope <file>.json` to
      # that file's JSON.
      # `to <name>.json|.txt <command…>` writes a command's stdout to designbook/out/<name> and prints
      # that path, for output longer than a run's tool shows.
      [ "$#" -ge 1 ] || usage
      book=/var/www/html/web/themes/custom/bb_theme/designbook
      out=
      if [ "$1" = to ]; then
        [ "$#" -ge 3 ] && [[ "$2" =~ ^[a-z0-9][a-z0-9.-]*\.(json|txt)$ ]] || usage
        out="designbook/out/$2"; shift 2
      fi
      refuse() { echo "Refused argument: $1" >&2; exit 1; }
      story() { echo "http://localhost:6006/iframe.html?id=$1&viewMode=story"; }
      revision() { [[ "$1" =~ ^[0-9a-f]{16}/[0-9a-f]{16}$ ]] || refuse "$1"; ref="$book/references/$1"; }
      relative() { safe "$1"; [[ "/$1/" != */../* ]] || refuse "$1"; }
      session=(--session anonymous)
      target() {
        if [[ "$1" =~ ^([a-z][a-z0-9-]*)@(/[A-Za-z0-9_./%=+,:@-]*)$ ]]; then
          [[ "${BASH_REMATCH[2]}/" != */../* ]] || refuse "$1"
          if [ "${BASH_REMATCH[1]}" = storybook ]; then
            url="http://localhost:6006${BASH_REMATCH[2]}"
          else
            url="http://localhost${BASH_REMATCH[2]}"; session=(--session "${BASH_REMATCH[1]}")
          fi
        else
          [[ "$1" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || refuse "$1"; url="$(story "$1")"
        fi
      }
      preludes=()
      prelude() {
        [ "$1" = none ] && return
        [[ "$1" =~ ^[A-Za-z0-9_-]+\.mjs$ ]] || refuse "$1"
        preludes=(--prelude "$book/preludes/$1")
      }
      # A CSS selector may carry spaces, combinators and brackets, never a leading '-'.
      selector='^[A-Za-z.#*[][][A-Za-z0-9_ .#*>+~:,()="'\''-]*$'
      case "$1" in
        start) [ "$#" = 1 ] || usage; set -- storybook start --port 6006 --force ;;
        stop|status) [ "$#" = 1 ] || usage; set -- storybook "$1" ;;
        check) [ "$#" = 2 ] || usage; safe "$2"; set -- storybook check "$(story "$2")" ;;
        session)
          [ "$#" = 2 ] && [[ "$2" =~ ^[a-z][a-z0-9-]*$ ]] && [ "$2" != anonymous ] || usage
          web env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash -c \
            'cd web/themes/custom/bb_theme && node /var/www/html/.bakers/scripts/designbook-session.mjs "$(drush uli --name "$1" --uri http://localhost --no-browser)" "designbook/sessions/$1.json"' \
            session "$2"
          ;;
        save)
          [ "$#" = 5 ] || usage
          safe "$4" "$5"; revision "$2"; target "$3"; prelude "$5"
          set -- reference save --reference "$ref" --url "$url" --state "$4" "${session[@]}" "${preludes[@]}"
          ;;
        capture-image)
          [ "$#" -ge 8 ] && [ "$#" -le 9 ] || usage
          safe "${@:4:5}"; revision "$2"; target "$3"; prelude "$8"
          [[ "$7" =~ ^[0-9]+$ ]] || refuse "$7"
          [ "$#" = 8 ] || [[ "$9" =~ $selector ]] || refuse "$9"
          set -- reference capture-image --reference "$ref" --path "$4--$5--$6.png" --url "$url" \
            --width "$7" --view "$4" --state "$6" --selector "${9:-}" "${session[@]}" "${preludes[@]}"
          ;;
        capture-file)
          [ "$#" = 4 ] || usage
          revision "$2"; relative "$3"; target "$4"
          set -- reference capture-file --reference "$ref" --path "$3" --url "$url" "${session[@]}"
          ;;
        build)
          [ "$#" = 1 ] || usage
          web env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash -c 'cd web/themes/custom/bb_theme && npx storybook build --output-dir storybook-static'
          ;;
        *)
          args=(); prev=
          for arg in "$@"; do
            if [[ "$arg" == -* ]]; then
              [[ "$arg" =~ ^--[a-z][a-z0-9-]*$ && "$arg" != --config* ]] || refuse "$arg"
            else
              [[ "$arg" != [/@]* && "/$arg/" != */../* && "$arg" != *[[:cntrl:]]* ]] || refuse "$arg"
              case "$prev" in
                --reference) [[ "$arg" =~ ^[0-9a-f]{16}/[0-9a-f]{16}$ ]] && arg="$book/references/$arg" ;;
                --owner) arg="${book%/designbook}/$arg" ;;
                --need|--scope) [[ "$arg" == *.json ]] || refuse "$arg"; arg="@json:$arg" ;;
              esac
            fi
            args+=("$arg"); prev="$arg"
          done
          set -- "${args[@]}"
          ;;
      esac
      web env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright ${out:+OUT="$out"} bash .bakers/scripts/designbook-cli.sh "$@"
      ;;
    playground-ticket)
      # <conductor_id> <title> [<state>]: a title may contain spaces, so it is checked loosely.
      [ "$#" -ge 2 ] && [ "$#" -le 3 ] || usage
      safe "$1" ${3:+"$3"}
      [[ "$2" != -* ]] || usage
      web drush php:script scripts/e2e/playground-ticket.php -- "$@"
      ;;
    down)
      # The marker goes first, so a failed stop still makes the next provision_up reinstall.
      [ "$#" = 0 ] || usage
      bash .bakers/scripts/ddev-own-project.sh
      rm -f .ddev/.bakers-test/profile
      exec ddev stop
      ;;
    *) echo "Unsupported provision_exec key: $key" >&2; exit 1 ;;
  esac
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
  recipe-test)
    bash .bakers/scripts/worktree-deps.sh
    bash .bakers/scripts/ddev-own-project.sh
    ddev provision --provider recipe-test
    ;;
  existing-config)
    bash .bakers/scripts/worktree-deps.sh
    bash .bakers/scripts/ddev-own-project.sh
    ddev provision --provider existing-config
    ;;
  existing-config-fresh)
    bash .bakers/scripts/worktree-deps.sh
    bash .bakers/scripts/ddev-own-project.sh
    ddev init --provider existing-config
    ;;
  *) echo "Unsupported provision profile: $1" >&2; exit 1 ;;
esac
