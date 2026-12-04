#!/usr/bin/env bash
# Fixed host entry point for the project's provision_up profiles and provision_exec keys.
#   .bakers/provision.sh <profile>
#   .bakers/provision.sh exec <key> [-- <argv…>]
# Each key runs one fixed command in the DDEV web container, except `down` on the host; keys with
# `args: true` pass only arguments that match the safe pattern below, never one starting with `-`.
set -euo pipefail

usage() { echo 'Usage: .bakers/provision.sh <profile> | exec <key> [-- <argv…>]' >&2; exit 1; }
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
      # The other reference commands need no browser:
      #   reference capture-location|publish|prelude|inspect|image|approval-write|approval-check|prepare|query|validate <flag> <value>…
      # --reference takes <revision>; --owner and a JSON flag (--capture, --contract, --request, --need,
      # --scope) a theme-relative path; the CLI reads --capture, --contract and --request itself, the
      # others are read here.
      # The browserless CLI and the static build run here too, so the host runs no Designbook:
      #   intake | plan | validate | instructions | compare-images <arg>…
      #   build   (storybook build into the theme's storybook-static/)
      # Their arguments are flags from a fixed list or values that pass `safe` without a `..`
      # segment, paths relative to the theme; --config*, --output and --flag=value are refused.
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
        reference)
          [ "$#" -ge 2 ] || usage
          case "$2" in capture-location|publish|prelude|inspect|image|approval-write|approval-check|prepare|query|validate) ;; *) usage ;; esac
          args=(reference "$2"); shift 2
          while [ "$#" -gt 0 ]; do
            [ "$#" -ge 2 ] || usage
            case "$1" in
              # The CLI reads --capture and --contract from the file; --need and --scope take the JSON itself.
              --capture|--contract|--request)
                relative "$2"; [[ "$2" == *.json ]] || refuse "$2"; args+=("$1" "$2") ;;
              --need|--scope)
                relative "$2"; [[ "$2" == *.json ]] || refuse "$2"; args+=("$1" "@json:$2") ;;
              --locator) [[ "$2" =~ $selector ]] || refuse "$2"; args+=("$1" "$2") ;;
              --note) [[ "$2" =~ ^[A-Za-z0-9][A-Za-z0-9\ .,:\;_()\'-]*$ ]] || refuse "$2"; args+=("$1" "$2") ;;
              --reference) revision "$2"; args+=("$1" "$ref") ;;
              --owner) relative "$2"; args+=("$1" "${book%/designbook}/$2") ;;
              --path) relative "$2"; args+=("$1" "$2") ;;
              --workflow-id|--state|--view|--subject|--status|--locator-kind|--depth|--limit) safe "$2"; args+=("$1" "$2") ;;
              *) refuse "$1" ;;
            esac
            shift 2
          done
          set -- "${args[@]}"
          ;;
        intake|plan|validate|instructions|compare-images)
          for arg in "${@:2}"; do
            case "$arg" in
              --palette|--ephemeral|--tasks|--name|--format|--task|--title|--data-file|--step|--workflow|--file|--reference|--actual|--diff|--threshold) ;;
              -*) refuse "$arg" ;;
              *) relative "$arg" ;;
            esac
          done
          ;;
        build)
          [ "$#" = 1 ] || usage
          web env PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright bash -c 'cd web/themes/custom/bb_theme && npx storybook build --output-dir storybook-static'
          ;;
        *) usage ;;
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
