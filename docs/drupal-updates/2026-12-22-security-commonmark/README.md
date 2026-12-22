# Security update of league/commonmark, 2026-12-22

- **Mode:** security. **Scope:** `league/commonmark`. **Trigger:** the CI job `composer_audit` failed on GHSA-3jp3-hwvj-8g9p (medium; about 32 KB of Markdown exhausts a 128M `memory_limit`; affected `>=2.6.0,<2.11.1`).
- **Environment:** Composer in a throwaway container of the DDEV web image, `--no-install --no-plugins --ignore-platform-reqs`, on a copy of `composer.json` and `composer.lock`.

| Package | Before | After | Reason |
|---|---|---|---|
| league/commonmark | 2.10.12 | 2.11.1 | Smallest fixed release |

`drupal/markdown_easy` requires it as `^2.4`. No other package changed, `composer.json` is unchanged: [lock-diff.txt](lock-diff.txt).

## Results

| Step | Exit | Log |
|---|---|---|
| composer audit --locked, before | 1, one advisory | [audit-before.json](audit-before.json) |
| composer update league/commonmark --minimal-changes | 0 | [composer-update.txt](composer-update.txt) |
| composer audit --locked, after | 0, no advisories (doctrine/common abandoned, no replacement) | [audit-after.txt](audit-after.txt) |

No DDEV site was updated: Composer ran with `--no-install`, so there is no local `updb`, `cim` or `config:status` log. The CI job `update_from_release` covers installation and deployment instead: it built the image from this lock file, installed release 0.30.0, ran the deployment (`updb`, `cim`) with the new image and passed its data checks.

## Patch ledger

No patch targets this package.
