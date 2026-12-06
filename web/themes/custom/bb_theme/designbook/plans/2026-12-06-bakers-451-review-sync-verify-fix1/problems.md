# Execution problems — sync-verify review fix1

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-07T01:05:00Z | compare-observations | compare-observations | all | `diff_percent` is diluted by the white 1440x900 frame (every pair ≤ 0.0069). `passed: true` is not evidence of a match; issues come from reading the paired images and pixel measurement. | None inside the sealed plan. |
| 2026-12-07T01:05:00Z | compare-observations | — | acceptance, inspector-related | In the approved reference scope but no live counterpart, so no pair (decided deviation). | None. |
| 2026-12-07T01:05:00Z | compare-observations | compare-observations | 7 unchanged pairs | sidebar, description, runs, documents, inspector-links/-relations/-code/-billing: both PNGs are byte-identical to the d1f3386af pair, so their judgment carries over unchanged. | None needed. |
