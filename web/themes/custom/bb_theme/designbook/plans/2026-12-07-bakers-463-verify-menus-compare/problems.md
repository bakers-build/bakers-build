# Execution problems — design-verify

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-08T00:30:00Z | compare-observations | compare-observations | all 34 | Every pair fails the 0.02 threshold; diff is dominated by framing (isolated 1440x900 region vs 1440x1345/1607/1445 full-scene reference). diff_percent/severity do not rank visual quality; the issues list holds the visual review. | None inside the sealed plan; same framing as BAKERS-451 rounds. |
| 2026-12-08T00:30:00Z | compare-observations | compare-observations | ticket-detail-addons-dialog-dialog | Isolated capture of the fixed-position dialog shows only an empty fragment. Dialog compared visually from the same-revision full-scene capture a14e4f82a5cc436e/6a82326eda124510. | None inside the sealed plan; a scene-wide capture would exceed the 64 KB package bound. |
