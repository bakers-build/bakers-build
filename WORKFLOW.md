# bakers.build — WORKFLOW

Invoke `bakers:bb-workflow` and follow it for the ticket's current state.

## bb-phase-provision

Drupal checks run on `provision_up('recipe-test')`, which reuses a ready `recipe-test` site.
A site whose database is behind the code (for example after a merge that brings an update hook)
gets `provision_exec('down')` first, which stops it and drops its reuse marker, so the next
`provision_up('recipe-test')` installs afresh. `config/sync` validation uses `provision_up('existing-config-fresh')` afterwards, a fresh
`existing-config` install at the same revision. The web container's commands are the
fixed `provision_exec` keys `phpcs`, `phpmd`, `phpstan`, `phpunit` and `phpunit-mariadb` (test paths), `paratest`
(one suite or path), `uli` (`[<persona>, <url>?]`), `playwright`
(spec paths), `playwright-cli`, `designbook` (Storybook, checks, captures, the static build and the
Designbook CLI) and `playground-ticket`. When the `ddev` tool is offered, use it
(`ddev(['drush', 'cr'])`), the environment runs inside the run and the keys are shortcuts; otherwise
use the `provision_exec` key, there is no free command. Either way PHPUnit takes explicit test
paths, never `--filter` or `--group`. Designbook work runs entirely
through `provision_exec('designbook', …)`; the host only edits files. A Designbook skill's
`npx storybook-addon-designbook …`, `_debo …` or `storybook start` means that key, never a host
process. Its plan, task-list and result files live under `web/themes/custom/bb_theme/designbook/`,
paths relative to the theme, because the container does not see a host scratch directory. Captures of
Drupal (`sync-verify`'s actual side) name `<persona>@<path>` as their target after
`provision_exec('designbook', ['session', <persona>])`; the key's other forms are listed in `.bakers/provision.sh`. `ddev_status`/`ddev_start`, or the `ddev` tool where it is offered, replace
project inspection and startup. Provisioning profiles use the fixed, protected `.bakers/provision.sh`
entry point; their implementation is read from that file on each call.
Under an isolating runtime (`BAKERS_RUNTIME_ISOLATES=1`) the run installs and builds itself:
`cd bakers-cli && pnpm install`, likewise in `docs`, and `npm ci` in `tests/skill-eval` for the core tests; the host installs nothing. Otherwise never run
`pnpm install` in a run: every setup profile
installs the `bakers-cli` and `docs` dependencies first, and `provision_up('deps')` installs them
alone for work that needs no site. A site profile's initialization installs and builds
`web/themes/custom/bb_theme`. A docs preview for functional checks or manual review starts with
`provision_up('docs-preview')`, which builds and serves `docs/`, and is shared with `ports_up docs`;
never run `vitepress preview` in a run. Storybook started with `provision_exec('designbook', ['start'])`
serves at `https://<project>.ddev.site:6007` and is shared with `ports_up storybook`. The Playwright suite and `playwright-cli` run through
`provision_exec('playwright', …)` and `provision_exec('playwright-cli', …)`. A server an agent starts in the
sandbox, such as Storybook, is reachable only within that same command. Skill and conductor
behavior is tested in the playground workspace that `.bakers/scripts/setup-test-project.sh` sets up; a
sandboxed run starts a playground conductor with `provision_up('conductor-e2e')` and stops or
restarts it through `provision_up` with the `conductor-e2e-stop` and `conductor-e2e-start` profiles. Core tests, Playwright, conductor and skill-behavior
setup: [testing](docs/bakers/testing.md#setup).

## bb-phase-work

Apply all matching rows.

| When | Skill |
|---|---|
| Planning, writing, changing or reviewing tests (any test tool) | `testing` |
| `web/modules/custom/`, `web/themes/custom/`, `recipes/`, `config/` | `drupal-developer` |
| Drupal core or contrib updates | `drupal-update` |
| Components and stories under `web/themes/custom/bb_theme/` | `designbook:design-component` |
| Scenes under `web/themes/custom/bb_theme/` | `designbook:design-screen`, or `designbook:design-shell` for the application shell |
| Entity mappings under `web/themes/custom/bb_theme/` | `designbook:design-entity` |
| Design tokens under `web/themes/custom/bb_theme/` | `designbook:tokens`, then `designbook:css-generate` for the token CSS |
| Storybook for Designbook work under `web/themes/custom/bb_theme/` | `designbook:sb`, run through `provision_exec('designbook', …)` |
| Work from a design reference (Figma, Claude Design) under `web/themes/custom/bb_theme/` | `designbook:extract-reference` first |
| Scenes or screens built from a design reference | `designbook:design-verify` last, `designbook:repair` for its findings |
| Skills, frontmatter or plugin manifests | `mattpocock-skills:writing-for-agents`, `ponytail:ponytail` |

*Ship*: version command `pnpm --dir bakers-cli run release:version <SHA> --notes -`; npm package
`@bakers-build/bakers`. Block when a breaking (`!`) server commit is in the batch and none raises
`min_client_version`. Its fix, made by the ship: set it to the planned release version in both
`bb_core.settings` homes and in the client version the Playwright features send, title
`fix(server): require bakers <version> or newer to claim work`.

## bb-phase-validate

Apply all matching rows to the plan and final diff. Run each distinct command once per revision and
environment; reuse covered results, and do not separately rerun repository contracts already
included in core tests. Ticket-specific functional checks apply separately.

| When | Command |
|---|---|
| `docs/**` or documentation links | `cd docs && pnpm build && node --test scripts/manual.test.mjs scripts/marketplace.test.mjs scripts/addon-options.test.mjs` |
| bakers.build CLI, bakers.build skills, `WORKFLOW.md`, `scripts/**`, `.bakers/scripts/**`, `.bakers/provision.sh` or `tests/contract/**` | `cd bakers-cli && pnpm --filter @bakers-build/core test && pnpm lint` |
| bakers.build CLI source | Dependencies installed (see provision), then `cd bakers-cli && pnpm -r run build` |
| PHP implementation | PHP coding standards, mess detection and static analysis through `provision_exec('phpcs')`, `('phpmd')` and `('phpstan')` |
| Config in `config/sync/**` or a module's/recipe's `config/install`, `config/optional`, `config/` | `bash tests/config-sync/check-config-sync.sh` |
| Update or post-update hooks (`*.install`, `*.post_update.php`), or entity/field schema changes | `bash scripts/ci/update-from-release.sh`: the latest release image (`ghcr.io/bakers-build/bakers-build/php:<version>`) with seeded content, then the branch's image, `drush updb -y`, `drush cim -y`, and the hook's data checks (values carried over, removed storage gone). The CI job `update_from_release` runs it on pull requests that touch these paths; a run without Docker reads that job through `forge_checks` |
| `docker-compose*.yml`, `docker/**`, `komodo/**` | `bash tests/contract/compose.sh` |
| `.ddev/**` or `.bakers/provision.sh` | `bash tests/contract/ddev-provision.sh` |
| `.bakers/scripts/docs-preview*` | `bash tests/contract/docs-preview.sh` |
| `.github/workflows/**` | `bash tests/config-sync/check-ci-wiring.sh` |
| Web UI implementation | `cd web/themes/custom/bb_theme && pnpm run build && pnpm exec storybook build` |
| Web UI implementation | `bash tests/contract/layout-components.sh` |
| Web UI implementation, or `tests/contract/**` | `bash tests/contract/token-discipline.sh && bash tests/contract/time-format.sh && bash tests/contract/run-detail-overlay.sh && bash tests/contract/island-links.sh && node tests/contract/appearance.mjs && node tests/contract/icon-storybook.mjs && node tests/contract/period-range.mjs` |
| Playwright configuration, fixtures, steps or helpers | `cd tests/playwright && npm run typecheck && npm run test:unit` |
| Adding or removing component directories | `bash tests/contract/data-display-components.sh` |

## bb-phase-deliver

PHPUnit, browser E2E and config import run against the built Docker images in CI.

Fetch, push, open the PR, read checks and merge through the forge tools
(`bb-workflow` › `references/forge.md`). For GitHub, update the branch from its target (`forge_update_branch` in a run clone), push and wait
for the complete `GitHub checks` workflow and its aggregate `required`. PRs into `next` skip `image_gate`; it runs on the push to `next`
after the merge, before the develop deployment. PRs into `main` run it, and `required` fails without it, unless their tree already passed on `next`
([Checks](docs/bakers/github-migration.md#checks)). A failed check blocks
the PR; fix it on the branch and require green checks on the new revision. Protected `next` accepts
squashed feature PRs. Stable `main` accepts merge commits only from this repository's `next`,
preserving its tree and second parent.

Local runs are for debugging, never a substitute for the CI gate
([testing](docs/bakers/testing.md)).

### Before merge

The merge request title is the squash subject, verbatim, and the release notes are generated
from it: a Conventional Commits subject `type(scope)!: subject`, with `type` one of `feat`, `fix`,
`chore`, `docs`, `refactor`, `test`, `ci`, `build`, `perf`, an optional scope (`cli`, `server`, a
module) and `!` for a breaking change (`feat(stats): new vs. done flow chart`). The title lint job
and the merge refuse any other title; retitle the merge request before playing the gate.

## bb-phase-outtake

`test_as` accounts and their denial checks (`expect`) are `test_accounts` in
`.bakers/project.config.js` ([testing › Test users](docs/bakers/testing.md#test-users)): the one
whose rank and team the change needs (default `north-lead`), plus every account whose `expect` the
criteria check. Manual review gives each the entry point that `link('login', {user: <account>, path: <page>})`
returns ([DDEV logins](docs/bakers/ddev-logins.md));
on a `recipe-test` site the *Test personas* buttons on `/user/login` are the fallback.

*Process check*, at the end of `working`: the run reviews its own course and adds a
*Process check* section to its outtake and summary. It names what cost time or could run better
(environment, tools, waits, repeats), each with a concrete improvement, or says nothing did.

## bb-phase-transition

| State | Origin label |
|---|---|
| qualification | doing |
| plan | doing |
| working | doing |
| review | doing |
| done | review |
