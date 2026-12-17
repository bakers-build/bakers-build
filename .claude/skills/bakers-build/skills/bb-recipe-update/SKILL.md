---
name: bb-recipe-update
description: Recipe for tickets of type chore or ship — apply the listed updates with the project's update skill; a chore merges into the base branch, a hotfix into production first, then into development.
---

# Update

The project's WORKFLOW.md `## bb-phase-work` *Update* hint names the **update skill** that applies
the ticket's updates; this recipe owns only branches and merge requests.

A **hotfix** is a `ship` ticket whose `base_branch` is production's. One branch goes into
**production**, the `bakers_project_read` `environments` entry with that `branch`, then into
**development**, the entry the ticket names for it, else the one on the repository's
`default_branch`. The ticket's one environment sets the target of the forge tools.

**Fork check**: after `forge_fetch`, `git log origin/<base_branch>..HEAD` may list only this ticket's
update commits. Any other would reach production unreleased: stop; a person recreates the branch
from production.

## bb-gates

| Type | Gates |
|---|---|
| chore | default |
| ship | default |

## bb-state-qualification

### bb-phase-work

This recipe applies listed updates, never a batch of merged work. Type `ship` only when
production comes first, else `chore`. A run cannot change `base_branch`: ask a person to set a
hotfix's to production.

## bb-state-plan

### bb-phase-work

Publish a `summary` with the reason and stop when:

- the *Update* hint is missing or its skill cannot be loaded;
- a hotfix's one environment is not production, or has no `base_url`;
- a hotfix has no development environment, or its `branch` is production's;
- a hotfix fails the fork check.

Plan the updates with the update skill and its checks. A hotfix plan names both environments; its
approval authorizes both merges.

## bb-state-working

### bb-phase-work

Hotfix: `forge_fetch` with the development branch in `branches`, then
`git log <ref> --grep='^ref:<identifier>$'` on both remote branches. Found on:

- neither: repeat the fork check, then build;
- production only: go to deliver step 2, or step 4 when the ticket already holds development;
- both: go to deliver step 5.

Apply exactly the listed updates with the update skill and commit.

### bb-phase-deliver

A chore uses the frame's delivery. A hotfix replaces it and the frame's merge:

1. `forge_push`, `forge_pr_upsert` into production, `forge_checks` until `overall` is `success`,
   `forge_merge`.
2. Watch the merged SHA's deploy (`forge_checks`, `ref` that SHA), then expect HTTP 200 from
   production's `<base_url>/user/login`.
3. Only then swap production for development in one `bakers_ticket_update`
   (`environments_add`, `environments_remove`); `target_branch` must read back as its `branch`.
4. `forge_push` again (the merge may have deleted the branch), `forge_pr_upsert`, `forge_checks`
   until `success`, `forge_merge`.
5. Swap production back, the deployment record.

Pending, failed, conflicting or refused: publish an honest `summary` of what production already has;
STOP in working.

### bb-phase-transition

Hotfix: review is mandatory.

## bb-state-review

### bb-phase-work

Every listed update is in; the update skill's checks passed. Hotfix: both merge requests are merged
from one branch, production first, and production responds.

### bb-phase-transition

Hotfix: nothing is left to merge. `OK`: `done`. `Not OK`: stay in review and ask a person for a
follow-up ticket.
