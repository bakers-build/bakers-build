# Execution problems — sync-verify round 3

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-06T23:40:00Z | compare-observations | compare-observations | all | Both revisions store each subject on a white 1440x900 desktop frame, so `diff_percent` is diluted by the empty frame (every pair ≤ 0.0083, under the 0.02 threshold). `passed: true` is not evidence of a match. The issues come from inspecting the paired images. | None possible inside the sealed plan. A tighter measurement needs element-sized captures in a new capture revision. |
| 2026-12-06T23:40:00Z | compare-observations | — | acceptance, inspector-related | `scene-ticket-detail-acceptance` and `scene-ticket-detail-inspector-related` are in the approved reference scope but have no live counterpart, so they have no comparison pair. | None. Reported as findings outside the plan. |
