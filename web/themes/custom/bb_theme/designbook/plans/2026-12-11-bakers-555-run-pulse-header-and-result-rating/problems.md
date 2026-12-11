# Execution problems — design-screen

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-11T13:45:00Z | write-scene | write-scene | ticket-detail (testing) … (closed) | Each `write-scene` result is the whole scene file and `plan done` checks siblings against the frozen baseline, so submitting the second task on top of the first fails ("sibling scenes do not match the frozen baseline"), and each accepted submission overwrites the earlier ones. | Each task submitted as baseline + its own sealed delta (all 9 accepted); the final file is the baseline with all 9 sealed deltas spliced in, checked semantically equal to baseline + deltas. Task outcome unaffected; the defect is in the CLI. |
