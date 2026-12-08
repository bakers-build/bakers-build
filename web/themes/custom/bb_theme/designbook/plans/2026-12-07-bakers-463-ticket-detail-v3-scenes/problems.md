# Execution problems — design-screen

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-07T21:20:00Z | write-scene | write-scene | all 11 `ticket-detail (…)` scenes | Each task's `scene-file` must equal the frozen baseline plus only its own scene ("sibling scenes do not match the frozen baseline" for a file that also holds an earlier task's scene), and `plan done` writes the whole file. So sequential write-scene tasks on one scenes file erase each other: after the second task only that task's scene remained. | Each task submitted as baseline + its own scene (all 11 validated, 18/18 done). The CLI-written block of every scene was captured and the 11 blocks spliced after `ticket-detail` in plan order; each scene's `items` and `docs` deep-equal its sealed params. Resolved; kept as a record of the contract defect. |
