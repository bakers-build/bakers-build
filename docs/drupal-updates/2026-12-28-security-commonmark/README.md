# Security update of league/commonmark, 2026-12-28

- **Mode:** security. **Scope:** `league/commonmark`. **Trigger:** `composer audit` reports GHSA-5gh6-chcf-gvwv (medium; denial of service through unlimited fetching in the Embed extension; affected `>=2.3.0,<2.12.0`).
- **Environment:** Composer in a throwaway container, `--no-install --no-plugins --ignore-platform-reqs`, on a copy of `composer.json` and `composer.lock`.

| Package | Before | After | Reason |
|---|---|---|---|
| league/commonmark | 2.11.1 | 2.12.0 | Smallest fixed release |

`drupal/markdown_easy` requires it as `^2.4`. No other package changed, `composer.json` is unchanged: [lock-diff.txt](lock-diff.txt).

## Results

| Step | Exit | Log |
|---|---|---|
| composer audit --locked, before | 1, 12 advisories in 4 packages, one for league/commonmark | [audit-before.json](audit-before.json) |
| composer update league/commonmark:2.12.0 --minimal-changes | 0 | [composer-update.txt](composer-update.txt) |
| composer audit --locked, after | 1, 11 advisories in 3 packages, none for league/commonmark | [audit-after.txt](audit-after.txt) |

## Remaining advisories, out of scope

`egulias/email-validator` (2, high), `masterminds/html5` (8, highest high) and `nette/utils` (1, low). `doctrine/common` is abandoned, without a replacement.

## Patch ledger

No patch targets this package.
