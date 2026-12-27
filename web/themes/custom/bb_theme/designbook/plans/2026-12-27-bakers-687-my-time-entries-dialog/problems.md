# Execution problems — design-screen

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-27T20:02:26Z | write-scene | write-scene | the three dialog scenes of `tickets.section.scenes.yml` | `plan done` checks siblings against the frozen baseline ("sibling scenes do not match the frozen baseline"), so a second scene on the same file is refused, and each accepted submission overwrites the earlier ones. | Each task submitted as baseline + its own sealed scene (4/4 accepted); the final file is the baseline with all four appended, checked deep-equal to baseline + sealed params. Date keys and times are quoted there, so YAML 1.1 readers keep them as text. Resolved; the defect is in the CLI. |
