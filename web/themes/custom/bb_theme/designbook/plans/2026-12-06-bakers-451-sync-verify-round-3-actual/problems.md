# Execution problems — extract-reference (role actual) / sync-verify round 3

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-06T23:30:00Z | intake | capture-location | scope | The request named 12 subjects, but round 2's capture block (copied exactly) holds 10. `scene-ticket-detail-acceptance` and `scene-ticket-detail-inspector-related` have no live node: the BB-142 main column has 3 sections (Description, Runs, Documents) and the inspector has only the Code and Billing disclosures (`reference inspect` on the main column and on the aside). | None possible. The capture keeps round 2's 10 subjects and locators; the two subjects get no actual cell. |
| 2026-12-06T23:30:00Z | intake | capture-location | revision | The workflow id `bakers-451-sync-verify-round-3-actual` resolves to revision `1f20f2184d5917e7` under the same id `6741836ddc6fbc28` as round 2. | None needed. |
