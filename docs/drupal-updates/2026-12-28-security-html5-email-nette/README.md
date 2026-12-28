# Security update of masterminds/html5, egulias/email-validator and nette/utils, 2026-12-28

- **Mode:** security. **Scope:** the three packages below. **Trigger:** the CI job `composer_audit` failed on `next` with 11 advisories for them.
- **Environment:** Composer in the DDEV web container, on a `recipe-test` site installed with the old versions.

| Package | Before | After | Reason |
|---|---|---|---|
| masterminds/html5 | 2.12.0 | 2.15.1 | First version with the nesting limit; 2.12.x has no fixed release |
| egulias/email-validator | 4.0.5 | 4.0.7 | Fixes both high advisories |
| nette/utils | 4.1.6 | 4.1.7 | First version outside the affected range |

No other package changed: [lock-diff.txt](lock-diff.txt).

## The html5 alias

`drupal/core-recommended` 11.5.1 allows only `masterminds/html5` `~2.12.0`; `drupal/core` itself allows `^2.12.0`. The root `composer.json` therefore requires `2.15.1 as 2.12.0`. This keeps every other version pin of `core-recommended`, but fixes the html5 version by hand: remove the alias once `core-recommended` allows 2.15.1 or later.

## Results

| Step | Exit | Log |
|---|---|---|
| composer audit --locked, before | 1, 11 advisories in 3 packages | [audit-before.txt](audit-before.txt) |
| composer update masterminds/html5 egulias/email-validator:4.0.7 nette/utils:4.1.7 --minimal-changes | 0 | [composer-update.txt](composer-update.txt) |
| composer audit --locked, after | 0, no advisories (doctrine/common abandoned, no replacement) | [audit-after.txt](audit-after.txt) |
| drush updb -y | 0, no pending updates | [updb.txt](updb.txt) |
| drush config:status, before and after | 0, identical output, so no config export | [config-status-before.txt](config-status-before.txt) |

The same Composer update without the alias was refused (exit 2) because of the `core-recommended` pin.

## Patch ledger

No patch targets these packages. The patches of `composer.json` are unchanged.
