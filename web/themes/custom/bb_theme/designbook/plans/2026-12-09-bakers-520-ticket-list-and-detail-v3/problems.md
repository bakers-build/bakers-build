# Execution problems — design-screen

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-09T14:45:00Z | write-scene | write-scene | all 8 `tickets.section.scenes.yml` scenes | Same contract defect as `2026-12-07-bakers-463-ticket-detail-v3-scenes/problems.md`: each task's `scene-file` must equal the frozen baseline plus only its own scene, and `plan done` writes the whole file, so sequential tasks erase each other. | Each task submitted as baseline + its own scene (8/8 validated). The CLI-written block of every scene was captured and the 8 blocks spliced into the baseline at their positions; each scene's `items` and `docs` deep-equal its sealed params, sibling scenes, their order and file metadata are unchanged. Resolved; kept as a record of the contract defect. |
