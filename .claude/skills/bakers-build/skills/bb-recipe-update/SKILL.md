---
name: bb-recipe-update
description: Recipe for tickets of type chore or ship — apply listed updates; a chore merges into the base branch, a hotfix into production first, then development.
---

# Update

WORKFLOW.md's `## bb-phase-work` *Update* hint names the **update skill**; this recipe owns only
branches and merge requests.

A **hotfix** is a `ship` ticket whose `base_branch` is production's. One branch goes into
**production**, the `bakers_project_read` `environments` entry with that `branch`, then
**development**, the entry on `default_branch`.

**Fork check**: after `forge_fetch`, `git log origin/<base_branch>..HEAD` lists only this ticket's
commits. Others would reach production unreleased: stop; a person recreates the branch.

## bb-gates

| Type | Gates |
|---|---|
| chore | default |
| ship | default |

## bb-state-qualification

### bb-phase-work

For listed updates, never merged work. Type `ship` only when production comes first, else `chore`.
Only a person can set a hotfix's `base_branch` to production: ask.

## bb-state-plan

### bb-phase-work

Publish a `summary` with the reason and stop when:

- the *Update* hint is missing or its skill cannot load;
- a hotfix's one environment is not production, or has no `base_url`;
- its development environment is missing or on production's `branch`;
- the fork check fails.

Plan with the update skill and its checks. A hotfix plan names both environments; approval covers
both merges.

## bb-state-working

### bb-phase-work

Hotfix: `forge_fetch` with development in `branches`, then
`git log <ref> --grep='^ref:<identifier>$'` on both remote branches. Found on:

- neither: fork check, then build;
- production only: deliver step 2, or step 4 when the ticket holds development;
- both: deliver step 5.

Apply only listed updates; commit.

### bb-phase-deliver

A hotfix replaces the frame's delivery and merge; save both merge request links, production's and
development's, on the ticket:

1. `forge_push`, `forge_pr_upsert` into production, `forge_checks` until `success`,
   `forge_merge`.
2. Watch the merged SHA's deploy (`forge_checks` `ref`), then expect HTTP 200 from
   production's `<base_url>/user/login`.
3. Only then swap production for development in one `bakers_ticket_update`;
   `target_branch` must read back as its `branch`.
4. Repeat the working fetch. `origin/<branch_name>` ahead is a conflict resolution:
   `git merge --ff-only` it; if read-only paths refuse, a developer moves the runner's local
   ticket branch there. Merge development: `forge_update_branch`, or `git merge` outside a run clone.
   - Conflict: `git merge --abort` if unfinished, restore the branch with `forge_push`, stop.
   - `git diff --quiet origin/<development> HEAD` succeeds: step 5.
   - Nothing changed and no second merge request open: `git commit --allow-empty`, else
     production's checks count.

   `forge_push`, `forge_pr_upsert`, `forge_checks` until `success`, `forge_merge`.
5. Swap production back.

Pending, failed, conflicting or refused: publish a `summary` of what production has; STOP in
working. On a conflict, ask a person to push the resolution to `<branch_name>` and rerun, not merge;
merging by hand needs the `ref:<identifier>` trailer.

### bb-phase-transition

Hotfix: review is mandatory.

## bb-state-review

### bb-phase-work

Every update is in; the update skill's checks passed. Hotfix: production merged first
and responds; development has the update.

### bb-phase-transition

Hotfix: nothing to merge. `OK`: `done`. `Not OK`: stay, ask for a follow-up ticket.
