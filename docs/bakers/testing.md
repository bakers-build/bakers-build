# Testing in the bakers.build repository

Repository-internal test rules: who the test users are, how environments are set up, how tests are
selected and where they run. `CLAUDE.md` points here; `WORKFLOW.md` names the commands.
This document owns the project's PHPUnit selection and database rules. The generic DDEV
adapter reads these project instructions; persona access follows [DDEV logins](ddev-logins.md).
The [development skill ledger](development-skills.md) records dependencies, public source
revisions and the repository-owned project skills.

## Where tests run

PHPUnit and browser E2E are **not** per-revision checks. They run **once, in the CI merge gate**,
immediately before the merge request is merged, against the images that deploy (`WORKFLOW.md` ›
*deliver*). Local runs are for debugging a failure or selecting affected tests, never a substitute
for the gate. From a run, when the `ddev` tool is offered (the runtime runs the environment inside
the run), call the `ddev …` command directly through it, for example
`ddev(['exec', '--raw', '--', './vendor/bin/phpunit', '--configuration=phpunit.xml', '<path>'])` (every check:
`WORKFLOW.md` › *bb-phase-provision*). On `system`, run the same `ddev` commands in the shell. On
another host runtime, read the CI results through `forge_checks`.

The static gates ([rules](conventions.md#bakers-cli)) run in the CI job `conductor`, also for a
PHP-only pull request.

| When | Command |
|---|---|
| CLI source, or PHP in `web/modules/custom` | `cd bakers-cli && pnpm duplication` (or `ddev jscpd`): copy-pasted code; needs only the `bakers-cli` dependencies |
| CLI source | `cd bakers-cli && pnpm lint && pnpm unused` (or `ddev knip`): lint gates, unused code |
| PHP implementation | `ddev exec ./vendor/bin/phpunit --configuration=phpunit.xml <path/to/AffectedTest.php> …` |
| Web UI implementation or Playwright behavior changes | `cd tests/playwright && npm test -- --list <affected-generated-feature-path> … && npm test -- <affected-generated-feature-path> …` |

## Setup

| When | Setup |
|---|---|
| Core tests | Use Node >=22.22.0 and install the offline skill-evaluation dependency once with `npm ci --prefix tests/skill-eval`, as the CI runner job does. |
| Playwright checks | Install dependencies once with `cd tests/playwright && npm ci`; `ddev init` does it in the web container. Installation uses the public npm registry without credentials. Unit/type checks need no browser or Drupal; discovery also works without a site using `PLAYWRIGHT_BASE_URL=http://127.0.0.1:9 npm test -- --list`. Browser checks and `playwright-cli` run in DDEV's `playwright` service (`.ddev/docker-compose.playwright.yaml`, the official image matching the lock), which reaches the site at `http://web` and runs drush in web through `docker/e2e/drush` over the Docker socket: `ddev(['exec', '--raw', '-s', 'playwright', '-d', '/var/www/html/tests/playwright', '--', 'npm', 'test', '--', '<spec path>'])`, or `ddev(['exec', '--raw', '-s', 'playwright', '--', 'playwright-cli', 'open', 'http://web/<path>'])`, which runs in the worktree root and reads `.playwright/cli.config.json`. The pinned `@playwright/cli` bundles an alpha playwright-core, so its own Chromium revision sits beside the suite's in the image's `/ms-playwright`. That execution is the container's. The `playwright` service mounts the Docker socket, so code the run wrote (`tests/playwright` npm scripts) controls that Docker daemon: inside an sbx or microsandbox VM that is the VM's own, on a host DDEV it is root on the host; run a branch's suite there only after review. On macOS or without `/var/run/docker.sock` (rootless Docker, colima) the socket and its group may not match and drush in that service fails. Both containers run with the boundary described in [tools](/addons/build/tools): `.ddev/config.yaml` omits the SSH agent and blanks the `KEYTEC_*` registry tokens, but any other `web_environment` entry of the machine's global DDEV config still reaches the container, and the run controls the code these commands execute (`package.json` scripts, `vendor/`), so a key still runs run-written code in the container. Measured under Claude Code's sandbox, headless Chromium starts inside it, but its proxy refuses loopback targets such as the `.ddev.site` URL and its filesystem rules deny the Docker socket that drush needs. Verified matrix: Claude Code 2.1.319 with its sandbox (bubblewrap, filtering proxy) in a runner run, Linux 6.12 (Debian 13), DDEV v1.25.5. Codex is not verified on this path. Keep a run under about five minutes per call, or start it in the background and read its report from the worktree. |
| Drupal checks | Start with a verified `recipe-test` environment; otherwise `ddev init --provider recipe-test`. Then validate in order: (1) **recipe first** — run the project and ticket checks on `recipe-test` (explicit initialization always reinstalls), never importing `config/sync` there; (2) **config/sync last** — on a disposable site run `ddev init --provider existing-config`, `ddev drush updb -y`, `ddev drush cim -y`, `ddev drush cr`, `ddev drush status` and verify the affected behavior, without applying recipes to make it pass; (3) record provider, command, result and revision for both at the **same revision**; a fix after step 2 returns to step 1. Always name the provider: plain `ddev init` means `existing-config`. |
| Runner or skill behavior | Isolated workspace: `.bakers/scripts/setup-test-project.sh`; read its help and the fixture's committed workflow. Setup generates local configs. Commit the candidate workflow to the fixture branch and verify the dispatched worktree revision and that its run log shows `bb-workflow` and the recipe loaded. Register with `bakers runner once`; use the normal workspace connection to create and assign a local ticket (type `chore`, recipe `matt`) in `working`. Start Runner with the default worker connection and observe the worker. Release the test setup with `.bakers/scripts/teardown-test-project.sh`. |
| Runner behavior from a sandboxed run | Start it with `provision_up('conductor-e2e')`: outside the sandbox it provisions `recipe-test`, resets and sets up the playground, builds this worktree's CLI, lowers `min_client_version` to `0.0.1` on this local `*.ddev.site` site only (the source build reports `0.0.1`) and starts a detached playground runner. The result names the conductor_id, pid, log (`workspaces/bakers-playground/.bakers/log.txt`) and the config files the run may edit (`workspaces/bakers-playground/.bakers/project.config.js`). Put a ticket in front of it with the printed `ddev(['drush', 'php:script', 'scripts/e2e/playground-ticket.php', '--', <conductor_id>, '<title>', <state>?])` (a `chore` with recipe `matt`, default state `working`). That needs an sbx or microsandbox run: a host runtime has no `ddev` tool, so there a person runs the same arguments with `ddev` in the worktree. Every claimed ticket starts a paid agent run under the machine's agent policy. `provision_up('conductor-e2e-stop')` stops the runner and `provision_up('conductor-e2e-start')` starts it again without a reset, so a config edit takes effect. A repeated `conductor-e2e` call and `after_done` release runner and playground through `.bakers/scripts/teardown-test-project.sh`; its hard stop writes no `offline`, so the record turns `offline` when its lease expires and cron runs. Served `states` are written when the runner is first registered, so a config edit cannot change them; edit other settings such as `poll_interval_ms` in the playground's `project.config.js`. |
| Docs preview | Start it with `provision_up('docs-preview')`: outside the sandbox the runner installs the `docs` dependencies, builds the site and serves the build detached on a free `127.0.0.1` port, and the result names the URL. It needs a Linux host (`/proc`, `setsid`), as the ports addon does. Share it with `ports_up docs` for the reviewer link. A repeated call replaces the preview with a new build, one per worktree; `after_done` stops it when the ticket is done. A run never starts `vitepress preview` itself: inside the sandbox nobody else can reach it and `ports_up` cannot find it. |
| Skill availability | Agent environment's own installation and discovery facilities. |

## Local DDEV preparation

Standard DDEV, Node, Composer and the existing Node package tools are sufficient; no DDEV addon
or keytec-ai configuration tool is required. From the selected checkout root:

```sh
node .bakers/scripts/setup-worktree.mjs       # public env/identity only; leaves DDEV stopped
bash .bakers/scripts/worktree-post.sh           # also registers the DDEV project and prepares the CLI/test workspace
ddev init --provider recipe-test     # explicit database replacement, builds and seeds
```

The runner calls `worktree-post.sh`, which prepares env and registers the worktree's DDEV
project (`ddev config --auto`, no containers) before checking its bootstrap sentinel. An
unregistered worktree makes DDEV fall back to the registered parent checkout, so the DDEV hooks
and agent tools refuse to run until `ddev describe` resolves the worktree itself.
The script copies missing parent client/audience settings, sets the worktree-local base URL, and
runs `setup-test-project.sh --workspace-only`. Only that setup script owns the conditional CLI
build. Hooks remain runner best-effort; a failed hook is not proof of a usable environment.

`ddev init` defaults to `existing-config`; `recipe` installs the Bakers recipe and playground seed,
while `recipe-test` installs that recipe and the test seed. It starts DDEV, installs Composer
packages, builds the theme and installs locally through Drush or the recipe installer. It never
pulls, downloads or imports a database. Every explicit init reinstalls the
selected local database. Legacy `--fresh` is accepted with the same behavior. Bootstrap and
workspace reuse never invoke init. An installed site missing the requested project fails with
recovery guidance instead of being automatically reinstalled.

Only `DDEV_WORKTREE_NAME` and its derived `PLAYWRIGHT_BASE_URL` are written to gitignored
`.env.ddev`; `.ddev/config.worktree.yaml` carries the same name. Existing overlay/env names must
agree. A primary checkout keeps its configured name; new linked worktrees use a bounded readable
prefix and canonical-path hash. Playground clones retain their path-hashed overlay. Ambient host
or ticket variables are never exported. Playwright precedence is explicit process URL, file URL,
file name-derived URL, then ambient DDEV URL.

Setup preserves unrelated bytes, including quoted multiline env values, and rejects unsupported
selected values, conflicting identities and symlink outputs. Writes are atomic and private, with
the overlay written first so retry repairs a missing env file. A per-worktree directory lock
serializes setup. Retrying recovers a dead process's lock; a live or unrecognized lock fails
with an actionable message instead of permitting overlapping writes. Keep legacy `.ddev/.env`
and `.ddev/.env.web` private; project setup no longer generates or reads them. DDEV's pre-start hook
writes only `DOCKER_SOCK_GID` into `.ddev/.env`, keeps its other lines and makes it readable by its
owner alone. Mixed local settings are never deleted automatically.

The QA commands `phpcs`, `phpmd` and `phpstan` use Composer's binaries and the project rulesets;
`jscpd` and `knip` run `pnpm duplication` and `pnpm unused` of `bakers-cli`. Other addon QA commands and generic snapshot, multisite and config-feed
machinery have been removed. The standalone playground uses its own `ddev init` for a minimal
Drupal installation; it is not a full recipe-test control plane.

### Private network (Headscale)

DDEV runs Headscale with the `vpn` profile's config at `https://vpn.<project>.ddev.site`
(`.ddev/docker-compose.headscale.yaml`; `tests/contract/compose.sh` keeps both configs equal). It
signs in through the site: `ddev start` creates missing OAuth keys in the `oauth_keys` volume, and
the recipe installers write the `headscale` client (`drush bb:vpn-client`). A Tailscale client on the `ddev_default` network that
trusts the mkcert root logs in with
`tailscale up --login-server https://vpn.<project>.ddev.site`.
Headscale waits for `ddev init` to finish: a request during the install breaks the site's cache.

`bash tests/e2e/vpn/run.sh` runs the whole flow on a `recipe-test` site in about five minutes: a runner
joins `north-bot-runner`, `north-lead` signs in and gets SSH, `south-lead` does not, and leaving the
team or a block ends access. It then does the same with a second Headscale as a workspace's own, through
`bakers tailscale sync`, where `north-lead` joins with `bakers tailscale up`; `run.sh site` or `run.sh own` runs one half. It uses this host's `tailscale` binaries in containers, needs a built
`bakers-cli`, and restores the site and the network. No CI job runs it, because CI has no Headscale
with a trusted certificate; run it by hand for a change to the network, its login, sync or join.

## Config export check at commit

`.githooks/pre-commit` runs `scripts/check-config-export-clean.sh` in DDEV, only when the commit touches
`config/sync/`, `composer.lock`, module config or recipes, and skips when DDEV is down. Enable it once per
clone with `git config core.hooksPath .githooks`. Run worktrees pin `core.hooksPath=/dev/null` on purpose,
so there run `ddev exec scripts/check-config-export-clean.sh` before committing config changes.

## Test selection

Select tests by affected behavior: include created/changed tests **and every affected consumer of
changed shared helpers, fixtures or configuration**. Search callers before choosing the union. If
impact cannot be bounded, run the relevant full suite and state why. Preserve role/permission
assertions, independent scenarios and both JS/no-JS consumers when affected.

For PHPUnit, list and run the affected classes by explicit path, never `--filter` or `--group`:
these can report `No tests executed!` with exit 0. An empty discovery is a failed selection, not
PASS. Use discovery output for counts; the CI merge gate owns the full `unit-kernel` suite. A full local run, when
required by impact or the ticket's verification plan, uses ParaTest with **four workers** and one
path or suite (never a path list):
`ddev exec ./vendor/bin/paratest --configuration=phpunit.xml --testsuite unit-kernel --processes 4` (from a run `ddev(['exec', '--raw', '--', './vendor/bin/paratest', …])` the same way)

PHPUnit uses sqlite `:memory:` by default. Production uses MariaDB, so a MariaDB-dependent defect
can pass here: assert on values, not on the database's formatting (e.g. decimal scale `'0.8'` vs
`'0.8000'`). A check that needs MariaDB (every Functional test) sets it **inside the container**:
`ddev exec bash -c 'SIMPLETEST_DB=mysql://db:db@db/db ./vendor/bin/phpunit --configuration=phpunit.xml <path>'`
(from a run `ddev(['exec', '--raw', '--', 'env', 'SIMPLETEST_DB=mysql://db:db@db/db', './vendor/bin/phpunit', '--configuration=phpunit.xml', '<path>'])`);
exporting it on the host silently keeps sqlite.

Browser E2E uses Playwright, never PHPUnit. Navigation scenarios click twice. List the affected
selection first and require a non-empty list matching the executed report. The
[suite README](../../tests/playwright/README.md#install--run) shows generated paths and shared-helper
selection. The merge gate's `e2e` job runs the full suite, `@functional` included; do not launch that subset again.
Ad-hoc browser walks follow `@bakers-build/bb-workflow` › `references/browser.md`; the existing suite remains a separate gate.
Changed skill behavior requires a real worker example selected in the ticket.

## Test users

The `recipe-test` world (recipe `bb_e2e`) is two bakeries: **Northside Bakery** (the default
workspace, slug `bakers`) and **Southside Bakery** (slug `other`). Every account but the service
account `fixture-automation` (which may carry no address) lives on the reserved `@example.test` domain. Accounts with a password use **`Bb-test-login-426!`** (Playwright
`httpCredentials`, JSON:API basic auth); the others are reached through the persona picker,
Playwright's `authProvider` or a magic link.

**Naming rule.** A persona is named `<bakery>-<rank>` or after the one property that makes it a
persona (`site-admin`, `both-bakeries`, `no-bakery`); personas are shared and read-only, so
parallel scenarios can use them together. An account a scenario modifies (its rank, its own
settings or mailbox, or what it creates), or one that needs a site role or a team rank no persona
carries, is a fixture account named `fixture-<purpose>`.

**Test accounts.** The personas agents test as are `test_accounts` in `.bakers/project.config.js`
([Test accounts](../configuration/project/test-accounts.md)); each one's `expect` (`denied`,
`read-only`) is the source of denial checks against a Northside ticket. `site-admin` is not listed.

**Persona picker.** On a `recipe-test` site, `/user/login` shows a *Test personas* section with one
button per active, human `@example.test` account: one click signs in as that account and lands like
a normal sign-in. The module (`bb_login_persona_test`) is installed by `bb_e2e` only, so the
section is absent on every other site.

| Persona | Bakery | Rank and teams | Use for |
|---|---|---|---|
| `north-lead` | Northside | lead; Design Crew | Default human persona: tickets, projects, machines, runners, templates |
| `north-contributor` | Northside | contributor; North Crew | Ordinary member reads and writes, project and team time |
| `north-member` | Northside | member; Platform Crew (no password) | Crew member, reviewer and worklog author |
| `north-guest` | Northside | guest; Platform Crew (ticket view, no update, no runner) | Guest and addon overlay access checks |
| `south-lead` | Southside | lead | Lead of the other bakery only |
| `south-contributor` | Southside | contributor; South Crew | Cross-workspace visibility checks |
| `south-member` | Southside | member (no password) | Member of the other bakery |
| `south-guest` | Southside | guest | Guest of the other bakery |
| `site-admin` | — | site role `login_administrator` | Admin walks, JSON:API basic auth in the Playwright API client |
| `both-bakeries` | both | member of each | Workspace chooser and switching |
| `no-bakery` | none | no membership | Empty landing, refused and 403 paths |

| Fixture account | Memberships or site role | Purpose |
|---|---|---|
| `fixture-agent` | Northside lead, Platform Crew, Southside member | Runner agent of `bakers-e2e-project` and the Runner test setup |
| `fixture-automation` | Northside contributor service account, Automation Crew (no password) | Execution identity of the seeded monthly trigger on *Monthly Drupal update*; owns the bot machine `north-bot-runner`, which `north-lead` sees through Automation Crew and `south-lead` does not |
| `fixture-onboarding` | Northside lead, Design Crew; onboarding not completed (scenarios reset it) | Onboarding wizard's first-project step: Yes, Later, invalid input |
| `fixture-onboarding-guest` | Northside guest; onboarding not completed (scenarios reset it) | Onboarding wizard without the first-project step |
| `fixture-app` | Northside lead, North Crew | Registers runners, which grants it the app rank |
| `fixture-lead` | Northside lead, North Crew | JSON:API lead matrix; lead of the disposable detail-card worlds |
| `fixture-workspace-owner` | none; each scenario provisions and owns its own workspace | Deletes its own workspace from Settings |
| `fixture-conductor-owner` | Northside contributor, only in Runner Owner Crew (not in API home's team) | Owns the edit and runner-properties runners and their machine |
| `fixture-claim-owner` | Northside contributor in API home's team | Owns the assignable JSON:API contract runners and claims with them |
| `fixture-foreign-lead` | Northside member, North Crew, Southside lead | A lead rank in another workspace grants nothing here |
| `fixture-api-machine` | site role `api_machine` | JSON:API machine registration matrix |
| `fixture-api-machine-app` | site role `api_machine`, Northside lead | JSON:API machine registration matrix |
| `fixture-api-machine-view` | site role `api_machine_view` | JSON:API machine registration matrix |
| `fixture-api-pagination` | site role `api_machine`, Northside member | Run pagination of its own runner |
| `fixture-api-pagination-other` | site role `api_machine`, Southside member | Owns the foreign runs the pagination counts must exclude |
| `fixture-api-manager` | site role `api_manager` | Entity administration form contracts (`recipe account "manager"`) |
| `fixture-api-roster` | site role `api_roster`, Northside member | Crew roster query filtering |
| `fixture-api-session` | site role `api_session`, Northside contributor, North Crew | Session writeback and comments over JSON:API |
| `fixture-api-stats-outsider` | site role `api_statistics_outsider` | Statistics access matrix |
| `fixture-crew-mate` | North Crew and South Crew, no workspace | Personal and team time across workspaces; scenarios grant it the team lead rank |
| `fixture-profile` | Northside member, Southside member | Saves its own position and background per workspace on the Profile tab |
| `fixture-favorites` | Northside lead, Southside member | Marks and unmarks its own favorite projects |
| `fixture-team-lead` | Northside contributor, North Crew lead | Team-lead edit rights and team time |
| `fixture-project-owner` | Northside contributor, North Crew | Edits the Settings of the project it owns |
| `fixture-workspace-only` | Northside member, no team | Workspace membership without project authority |
| `fixture-time-contributor` | Northside contributor, owner of Personal time crew | Personal time, work schedule and activity input; owns a crew, so it may read its own statistics |
| `fixture-settings` | Northside lead, Southside lead | Writes its own notification settings and work schedule |
| `fixture-north-creator` | Northside lead (no password) | Creates groups and teams in Northside |
| `fixture-south-creator` | Southside lead, Northside member (no password) | Creates groups and workspaces; a foreign lead rank grants no creation |
| `fixture-revocable` | Northside lead (no password) | Lead rank revoked mid-scenario |
| `fixture-mailbox` | no membership | Sign-up mail count for a known address |

Source of truth: `recipes/bb_e2e/content/user/*.yml` and `recipes/bb_e2e/config/user.role.*.yml`;
`tests/contract/test-users.sh` fails when this section and the seeded accounts drift apart.
