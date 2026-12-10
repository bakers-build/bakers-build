# AC6 re-measurement — ticket detail tabs

Reference: `references/3a2b0e29e246a9d7/1c5206badc9ff3a3` (`scene-ticket-detail-{comments,runs,activity}`, desktop, default).
Actual: `references/499ac6aa00000000/0000000000000002` (north-lead, full page, 1440 px), captured after the review repairs.
Tool: `compare-images` (odiff, threshold 0.1). Sealed sync-verify stays impossible (64 KB package limit, see `2026-12-08-bakers-499-sync-verify-compare/problems.md`).

| Page | diff_percent | Height ref / actual |
|---|---|---|
| comments | 22.11 % | 1291 / 1601 |
| runs | 21.87 % | 1291 / 1601 |
| activity | 22.08 % | 1291 / 1601 |

Most of the measured area is the page height and seed data (different titles, people, dates, run and event counts).

## Classified differences

| Page | Difference | Class |
|---|---|---|
| all | Breadcrumb, header subline, avatars, nav items, status bar, inspector rail (no "Properties" heading, no Related row, raw link URLs, Runner/Recipe placeholders) | Same on Overview; not this ticket (review `5bcef1ca`) |
| all | Order menu as "…" above the filter row | Accepted (AC6) |
| all | Day headings in the zone-heading style | Accepted (AC6) |
| comments | Kind positions instead of People/Agents | Accepted (AC2/AC6) |
| comments | Filled instead of outlined kind badges | Accepted (AC6) |
| runs | Step label "Working"/"Plan", Cancel run on the running run, one dot per badge | Fixed (F1, F2, F4) |
| runs | Table header band, runner not mono, step not bold, action links not underlined | BAKERS-463 styling drift (accepted) |
| activity | No ticket chip, clock time | Fixed (F3) |
| activity | Fields filter absent | Accepted (AC4/AC6) |
| activity | Avatar and fixed columns instead of a bullet with the actor inline | **Open**: not in the decided F3 repair, not in AC6's accepted list |
| activity | Statements name raw states ("→ working", "started work in working") where the scene says "moved … to Working" | **Open**: the activity kinds' own wording, not changed by this ticket |
