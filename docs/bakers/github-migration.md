# GitHub migration

GitHub is public with `next` as its default branch and `main` as stable. Both have active PR
and history-protection rules; [Checks](#checks) covers the required check.

## Checks

`.github/workflows/checks.yml` runs on `next`/`main` pushes, pull requests and manual dispatch. Its first job,
`changes`, runs `scripts/ci/github-changes.sh` and decides whether the test jobs run. They are
skipped in two cases:

- **Docs only.** A pull request that changes nothing outside `docs/`. `branch_policy`, `mr_title`
  and `docs_pages` still run; `docs_pages` includes the repository contracts that read `docs/`
  and need no package install. Not covered, although they read `docs/` too: `compose.sh`,
  `appearance.mjs`, and the CLI tests `ports-frp/tests/frp.test.ts`, `bakers-ui/tests/readme.test.ts`
  and `addon-guide.test.ts`. A docs change that breaks one of them fails the next code PR.
- **Release to `main` with a tested tree.** A pull request into `main`, or the push that merges it,
  whose tree equals the tree of its `next` commit, when that commit has a green `GitHub checks`
  push run on `next` whose tested images are still stored (30 days). `release.yml` then deploys
  the images of that `next` run.

In every other case, a failed lookup included, the test jobs run. The lookup uses the run's own
token and the Actions API. `next` itself is never skipped: its push run builds and tests the images
that both releases deploy.

The `required` aggregate ignores `composer_audit`. It fails if any other prerequisite fails or is cancelled, or is skipped for any
other reason than these two or the event rules under [Runner selection](#runner-selection). It must be a required status check on `main` **and** on `next`: the PR
into `next` is the only run of the PR checks for a release that reuses its `next` tree. Neither
branch requires up-to-date branches, so two PRs that pass alone but break together are caught only
as far as the after-merge jobs test them. `main` accepts merge commits only, preserving the frozen release second
parent.

The PHP, CLI, renderer (glibc and musl), theme/Storybook, configuration, compose, docs,
skill-version and title checks run the validation commands. The image gate builds
PHP, PHP-test, nginx, docs and the browser runner once. PHPUnit runs inside PHP-test;
recipe/browser/integration checks use those local images, followed by a separate
existing-config database. The Docker socket belongs only to the disposable job machine.
No registry credentials or shared deployment daemon are involved.

Image configuration IDs, layer identities, candidate tree, workflow run and attempt are
retained with the reports. These reports are evidence, not authorization to promote images.
The private registry rehearsal transfers verified images and checks their digest and image ID.
A real GitHub run must establish runner disk/time requirements and prove every gate before
required-check enforcement is considered verified.

The package rehearsal builds and verifies the existing complete package set and calculates
Conventional Commit release notes. No-change ranges produce no release notes. GitHub runs
use GitHub commit links.

## Next version allocation

Before allocating a next version, capture immutable published versions
for **every package** discovered by `prepare-publish.mjs`. Flatten their version lists into
one JSON array. A missing package query is a failed snapshot, not an empty package.

```sh
node bakers-cli/scripts/next-version.mjs 0.6.0 < published-versions.json
```

The allocator chooses a sequence above the highest observed next version, including partial
publication. A stable published at or above the base moves the base one patch past the highest
such stable, so a missing or not yet created release tag cannot keep `next` below `latest`. It
rejects a prerelease above that base, malformed input or an unfamiliar prerelease format. It does not read npm, reserve a version, publish,
resume a partial release or change dist-tags. The complete snapshot and exclusive publisher
lock are prerequisites; a concurrent writer invalidates the allocation.

Before enabling publication, reconcile every package from any partial attempt, verify exact
candidate/artifact identity and deployment evidence, and serialize the whole publication.
Do not add a second active next publisher.

## Remaining external evidence

A cleared candidate, real PR and separate fork PR, required-check rejection, package/GHCR
rights, transferable tested-image identity and setting `RELEASE_OWNER` to `github` remain necessary.
Consumer URL/default changes wait for reachable target repositories.

## Runner selection

Jobs run on WarpBuild runners in three tiers. Each tier reads a repository variable and falls back
to its WarpBuild label when the variable is unset:

| Tier | Variable | Default label | Jobs |
|---|---|---|---|
| checks | `RUNNER_CHECKS` | `warp-ubuntu-latest-x64-2x` | every `checks.yml` job except the after-merge jobs, including `required` and `report_failure`; `report_failure` in `release.yml` |
| image gate | `RUNNER_IMAGE_GATE` | `warp-ubuntu-latest-x64-16x` | `image_gate` in `checks.yml` (PHPUnit with 16 processes, Playwright with 6 workers) |
| after-merge | `RUNNER_AFTER_MERGE` | `warp-ubuntu-latest-x64-4x` | `composer_audit`, `tui_musl`, `release_rehearsal` in `checks.yml`; `release` in `release.yml`; `registry` and `transfer` in `registry-rehearsal.yml` |

The variable holds a JSON label or label array. To send a tier back to the self-hosted
`github-runner-1` (Docker via dind, one job at a time), set its variable; deleting it returns the
tier to WarpBuild:

```sh
gh variable set RUNNER_CHECKS --body '["self-hosted","github-runner-1"]'
gh variable set RUNNER_AFTER_MERGE --body '["self-hosted","github-runner-1"]'
gh variable delete RUNNER_CHECKS
gh variable delete RUNNER_AFTER_MERGE
```

The self-host lifecycle check has no workflow: it installs, restores and wipes a self-host stack
and needs a disposable machine with its own Docker, which the dind runners are not. Run
`scripts/ci/self-host-lifecycle.sh <from-version> <to-version> <workdir>` by hand on such a machine.

PHPUnit, browser/integration tests and config import continue using the images built
once by `scripts/ci/github-image-gate.sh` in `image_gate`. `image_gate`, `tui_musl` (musl
compatibility), `release_rehearsal` (package and release notes) and `composer_audit` (advisories
for locked Composer packages) are after-merge jobs. They run:

- on every push to `next` and `main` and on manual dispatch, except a push to `main` whose tree
  already passed on `next` ([Checks](#checks)). A push runs only these: the other
  checks already passed in the PR on the same tree. The push run exports the tested images that
  `release.yml` deploys (`next` to develop, `main` to app);
- on every PR into `main` whose tree has not passed on `next`. There, the aggregate `required` check fails when one of them
  except `composer_audit` fails or is skipped;
- not on PRs into `next`. There, `required` passes with them skipped, so their failures show up on
  the push to `next` and, except for `composer_audit` findings, block that deployment.

An audit finding blocks nothing: when the audit step finds an advisory or cannot finish, its job and the
run stay green, so `release.yml` still starts. A failure before that step (runner, container, checkout)
fails the run like any other job. `required` ignores the job's result either way. On `next` the finding
is filed as a ticket (below); on `main` and in PRs into `main` it is only in the job log. Abandoned
packages are reported in the log and file nothing.

When a push or dispatch run on `next` has a failed job or an audit finding, `report_failure` runs
`scripts/ci/github-failure-ticket.sh`. It signs in to `https://app.bakers.build` as a service
account and comments on the open BAKERS ticket titled `CI failure: GitHub checks on next`, or
creates that ticket as a `bug` with recipe `superpowers` (workflow `bb_work`) when none is open
and assigns it to the `cw-framework` runner with the label `auto`, so the runner carries it
to `done` without approvals; a comment on an open ticket leaves its labels alone. The comment or ticket names the failed jobs, the
commit and the run; for an audit finding it links the `composer_audit` job log, which names the
advisories. If only the audit found something, a failed report leaves the run green too. When the `release` job of `release.yml` fails on `next` or `main`, the
`report_failure` job of `release.yml` runs the same script for its own ticket,
`CI failure: GitHub release on <branch>`, so release and checks failures never share a ticket.
Both jobs need repository secrets `BB_CI_CLIENT_ID` and `BB_CI_CLIENT_SECRET` (the service
account's OAuth client).
The public fork full check passed; a separate probe confirmed secrets were absent and a write
to the base repository failed with HTTP 403.

## Private registry rehearsal

`registry-rehearsal.yml` runs only on the dedicated `ci/ghcr-rehearsal` branch or
explicit manual dispatch. It grants `packages: write` only to its image-gate job;
PR checks retain read-only permissions. After the full Docker/PHPUnit/browser/config
sequence passes, the same PHP, nginx and docs images are pushed to private
`ghcr.io/bakers-build/bakers-rehearsal-{php,nginx,docs}` packages with SHA/run tags.
The script rejects existing non-private packages before login, verifies visibility
after publication, pulls by digest and checks the image ID against the tested image.
Evidence is retained in `gate-reports/registry.txt`. No `latest`/`next` tags or
application deployment is performed. Public release clearance remains separate.

## Publisher handover

The prepared `release.yml` is disabled until repository variable `RELEASE_OWNER=github`.
It accepts successful same-repository branch push checks only, serializes each branch without
cancelling an active deployment, and uses the `release` environment. Its immutable plan artifact
binds the version allocation to the candidate and is reused on retries. npm publication verifies
existing package integrity and advances channel tags only after the complete package set exists.
The release imports the image archive of the successful source run, or of the `next` run whose tree
a `main` push reused, and checks its commit, tree, run, attempt, checksum and image IDs. Without
such an archive it fails; it never builds images itself. Version/revision labels are reproducible and may change the image
config; the tested filesystem layers must remain identical. It publishes candidate digests, promotes branch image tags,
deploys through Komodo, smoke-checks, then publishes npm. Stable releases tag the frozen second
parent and publish GitHub release notes and versioned/latest images.

Before enabling it:

1. Set the canonical GHCR packages `bakers-build/php`, `bakers-build/nginx`, `bakers-build/docs`
   public in Package settings and verify anonymous pulls. The rehearsal packages stay private.
   The PM bot image is published by `bakers-build/hermes-bot` as `ghcr.io/bakers-build/hermes-bot`;
   the old `bakers-build/pm-bot` package keeps its tags.
2. Protect GitHub's `release` environment for `next` and `main` and transfer npm/Komodo credentials
   into that environment. Update the versioned infra Resource Sync to GitHub/`next`, run the sync,
   and verify the standard stacks keep their identities, data volumes and secrets.
3. Capture current production image digests and npm channel values, then set GitHub's owner
   variable.
4. Verify the first next deployment and full package set. Stable production changes only through
   an explicit `next` → `main` promotion; do not relabel a next candidate as the old stable image.

Rollback disables and drains GitHub first, then restores the recorded Komodo source/image digests. Never move a published version backwards or overwrite immutable npm versions.
A failed partial npm attempt is resumed with its saved plan, not a freshly allocated version.
Public repository approval does not close outstanding third-party image/license provenance items.
