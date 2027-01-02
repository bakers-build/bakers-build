# Forge operations

Use served forge tools.
Scope: ticket branch/suffixes; target_branch else base_branch (variants: ticket branch).

- forge_fetch: include parents; check success.
- forge_update_branch: run clone merges target; follow `sync`.
- forge_push: force_with_lease after rewrites.
- forge_pr_upsert: open/update MR.
- forge_checks: poll; red `job_id` → forge_job_log.
- forge_rerun_failed: once/revision, if that log proves flake/infra; else fix the branch.
- forge_release_notes: ship: correct only its own release's notes, read back.
- forge_merge: only at explicitly authorized done.

Run clone: commit before ending; forge_push sends commits.

Tools enforce ownership, target, Conventional Commits title, checks, project merge method, deletion, trailer; fix refusals first. No forge tools: [fallback](forge-fallback.md).
