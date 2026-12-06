# Execution problems — extract-reference (role reference, round 2b)

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-06T16:20:00Z | sync-verify:intake | approval-check | e237007a9c1b22b6/1557e9ed458e0480 | `reference approval-check` exits 1 with `{"ok":false,"reason":"status: pending"}`. A human must approve the screenshots before the sync-verify plan can be sealed. | approval.yml written as `pending` (12 subjects, default, desktop). `designbook/out/sv2/tasks-compare.json` now binds this revision against actual `6741836ddc6fbc28/8e4496558074531c`. |
