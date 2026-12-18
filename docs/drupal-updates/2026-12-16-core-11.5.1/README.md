# Minor update, 2026-12-16: Drupal core 11.5.1

- **Mode:** minor. **Scope:** the six `drupal/core*` packages as one unit, plus `drupal/jsonapi_resources`.
- **Why:** `composer audit` reported SA-CORE-2026-020 and SA-CONTRIB-2026-0417 before the update ([audit-before.txt](audit-before.txt)); neither is left after it ([audit-after.txt](audit-after.txt)).
- **Environment:** this worktree's DDEV site, installed from `config/sync` on 11.3.23. Backup: a database dump from before the update (not committed).

| Package | Before | After | Reason |
|---|---|---|---|
| drupal/core and the five `drupal/core-*` packages | 11.3.23 | 11.5.1 | target |
| drupal/jsonapi_resources | 1.8.0 | 1.10.0 | SA-CONTRIB-2026-0417 |
| drupal/og | 2.0.2 | 2.0.2 + patch | scope change, see the ledger |
| drush/drush | 13.6.2 | 13.8.1 | scope change: 13.6 crashes in `drush deploy` on core 11.5 |
| guzzlehttp/guzzle, guzzlehttp/psr7 | 7.17.5, 2.13.7 | 7.19.1, 2.13.8 | GHSA-jxpx-53gf-mvvw, published 2026-12-17 while this update was in CI; lock file only: [guzzle-update.txt](guzzle-update.txt) |

Transitive changes follow from core's own constraints: [lock-diff.txt](lock-diff.txt).

## Patch ledger

| Patch | Package | Decision | Source, sha256 |
|---|---|---|---|
| `og-role-bulk-permissions.patch` | drupal/og 2.0.2 | **added**. On core 11.5 `OgRole` is a PHP fatal, because `RoleInterface` gained three methods. No og release contains the fix. Drop it with the first one that does. | unchanged commit `68d67f0b` of [og work item 3594178](https://git.drupalcode.org/project/og/-/work_items/3594178), `e59c6760…` |
| `display_builder-views-sources-schema.patch` | drupal/display_builder, version unchanged | kept | `a1ea2a67…` |
| `social_api-php84-nullable-request.patch` | drupal/social_api, version unchanged | kept | `17cc5c90…` |
| merge request 478 | drupal/ui_patterns, version unchanged | still ignored through `patches-ignore`, as `composer.json` explains; composer-patches names the package but applies nothing | declared by drupal/display_builder |

The og patch was added with `composer update --lock`, then `composer install`, both exit 0: [composer-og-patch.txt](composer-og-patch.txt).

## What core 11.5 changed for this code

- `AccessManager` stops at the first check that does not allow. A check that is neutral about an outsider hid the workspace match, so a foreign workspace answered 403 instead of 404. `BbWorkspaceRouteSubscriber` now orders the checks: entity and custom access first, then the match, then the rest. For three outsiders on the workspace and machine routes (387 combinations, six routes skipped for lack of fixture data) the status equals what the 11.3 evaluation gives.
- JSON:API lists withheld rows in `meta.omitted` only with `jsonapi.debug`. The CLI refuses a list on that field, so `BbCoreServiceProvider` sets the parameter and keeps the previous output.
- `description.attributes.id` is an object in Twig; `form_field` needs a string.
- Text fields need the `filter` module, also in kernel tests.
- Installing a theme replaces the container, so a view built before it keeps the old services.
- `UpdateRegistry` has a new property that Drush before 13.7.7 leaves unset, so `drush deploy`, the production deploy command, crashed in its deploy hook step. Only the CI job `update_from_release` showed it. The constraint moves from `~13.6.0` to `~13.8.1`, and no other package changes.
- The front controller runs through Symfony Runtime and needs the generated `web/autoload_runtime.php`.

## Configuration

`updb` changed eight objects: [config-export.diff](config-export.diff). Seven are committed. The added dependencies of `bb_team.full`, `user.compact` and `user.full` are not: they appear only when an existing display is saved again, a recipe install writes the shorter lists, and the recipe's strict check compares the two. The new `hidden.created` is kept.

Recipes on 11.5 save imported config instead of copying the file. Views therefore get the cache metadata core computes, and eleven shipped views did not match it, so a second recipe pass (`bb_e2e`) refused to run. Recipe and sync now carry the computed values. Where the stored `max-age` changes from 0 to -1 or the `user` context goes, the view's cache plugin is `none` or `search_api_none`, which keeps it uncached.

Content import validates UUIDs on 11.5. Six fixtures in `recipes/bb_e2e` had invalid ones and got new ones.

The objects that already differed before the update ([config-status-before.txt](config-status-before.txt)) otherwise stay as they were. `config:export` would rewrite them, so `scripts/check-config-export-clean.sh` (the local pre-commit hook) still reports them.

## Results

| Step | Exit | Log |
|---|---|---|
| composer update | 0 | [composer-update.txt](composer-update.txt) |
| drush updb -y | 0 | [updb.txt](updb.txt) |
| config:status after updb | the baseline plus the eight changed objects | [config-status-after-updb.txt](config-status-after-updb.txt) |
| drush cex -y | 0 | [config-export.txt](config-export.txt) |
| drush cim -y, then config:status | 0, the baseline | [config-import.txt](config-import.txt), [config-status-after-cim.txt](config-status-after-cim.txt) |
| second updb -y | 0, nothing pending | [updb-second.txt](updb-second.txt) |
| restored pre-update database: updb, cim, config:status, updb | 0, the baseline, nothing pending | [fresh-database.txt](fresh-database.txt) |
| front controller, same eight paths before and after | same statuses, except `/jsonapi` 500 before and 200 after | [before](front-controller-before.txt), [after](front-controller-after.txt) |
| drush update, then drush deploy -y | 0 | [drush-update.txt](drush-update.txt) |
| composer audit | 0, `doctrine/common` abandoned | [audit-after.txt](audit-after.txt) |
| phpcs, phpmd, phpstan | 0; PHPStan went from 628 findings to 0 with no baseline and one exception fewer | `ddev exec` |
| recipe install with `bb_e2e` fixtures (`recipe-test`) | 0 | not kept |
| browser suite, `--retries=1 --workers=6` | 1146 passed, 1 flaky, 8 failed. One failure was the 403/404 order, since fixed; seven needed the CLI build, which was missing. The three affected spec files then passed (59 tests). Repeated in full during review, see below | not kept |

"Error-detail lines" in the front controller logs are matches on asset URLs below `core/assets/vendor`, not error output.

## Review checks on `e37116abe`

| Check | Command | Result |
|---|---|---|
| recipe install with `bb_e2e` | `provision_up('recipe-test')` | exit 0 |
| full browser suite, with the CLI built | `cd tests/playwright && npm test -- --retries=1 --workers=6` | exit 0, 1155 passed |
| Playwright types and unit tests | `npm run typecheck`, `npm run test:unit` | exit 0, 36 passed |
| production images | `docker build --target php .`, `docker build --target nginx .` | exit 0 |
| those images under `docker-compose.yml`: install, then deploy | `docker compose run --rm install`, `docker compose up -d php nginx` | exit 0 |
| front controllers in those images, through nginx | `curl` on each path | `/` and `/admin` 302, `/user/login` and `/jsonapi` 200, `/update.php` 403, unknown path 404; no error details in any body |

The browser suite ran in DDEV, not in the built image. nginx answers 404 for `/core/install.php` where DDEV answers 200.
