# Execution problems — sync-verify

The `sync-verify` compare plan was NOT built or sealed; this folder holds only this log and the unsealed diff images.

| When | Step | Task | Title | Why | Attempted correction |
|---|---|---|---|---|---|
| 2026-12-08T10:50:00Z | sync-verify:intake | compare-observations | comments / runs / activity | `comparison.actual_query.fingerprint` (required, `^[a-f0-9]{64}$`) cannot be obtained: `reference prepare --request designbook/out/req-499-act-comments.json` exits 1 with `Subject live-ticket-detail-comments.component: 169382 exceeds 65536-byte package limit; narrow the subject/view/state selection` (runs and activity fail the same way, see the live plan's problems.md). The reference side prepares fine (comments fingerprint 1ac7e3a0e81c2bb63504aea4911cf46a225773c91405f3aa0868e0a2a7af6026). Without both fingerprints no valid task list exists for `plan build sync-verify`, so compare-observations, triage-config and outtake never ran and no score report exists. | Measured the image pairs with the CLI's own `compare-images` (diff-comments.png, diff-runs.png, diff-activity.png here) as unsealed evidence; findings were triaged by eye from the PNGs and the saved catalogues. A sealed comparison needs a new extraction definition whose actual subject fits the 64 KB package limit and that has a matching reference subject. |
