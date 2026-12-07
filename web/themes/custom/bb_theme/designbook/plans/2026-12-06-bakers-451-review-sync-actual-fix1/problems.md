# Execution problems — extract-reference (role actual) / sync-verify review fix1

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-07T00:55:00Z | intake | capture-location | scope | Reuses the d1f3386af capture block (10 subjects, prelude desktop-frame.mjs, digest unchanged). Acceptance and inspector-related have no live node. | None possible. |
| 2026-12-07T00:58:00Z | publish-capture | publish-capture | ticket-detail review actual fix1 | `reference publish` exited 1: `Publication requires meta.yml`. `plan done --task publish-capture` does not write the direct-submission `meta.yml`. | Wrote the publish task's `reference` result as JSON to `meta.yml` (same form as revision e94416548bdf82f2), then re-ran publish: exit 0. |
