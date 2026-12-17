---
name: bb-recipe-update
description: Recipe for tickets of type chore or ship — apply the listed updates with the project's update skill; a chore merges into the base branch, a hotfix into production first, then into development.
---

# Update

The ticket lists the updates. The project's WORKFLOW.md `## bb-phase-work` *Update* hint names the
**update skill** that applies them; this recipe owns only branches and merge requests.

A **hotfix** is a `ship` ticket: its one `environments` entry is production (`branch`, `base_url`)
and `base_branch` is that same branch, so the work starts from production. One branch goes into
production, then into the **development environment**: the `bakers_project_read` `environments` entry
the ticket names for it, else the one whose `branch` is the repository's `default_branch`. The
ticket's environment decides where `forge_pr_upsert` and `forge_merge` go.

## bb-gates

| Type | Gates |
|---|---|
| chore | default |
| ship | default |

## bb-state-qualification

### bb-phase-work

This recipe applies listed updates; a batch of merged work is none. Type `ship` only when they must
reach production first, else `chore`. A run cannot change `base_branch`: when a hotfix has another
one than production, ask a person to set it.

## bb-state-plan

### bb-phase-work

Publish a `summary` with the reason and stop when:

- the *Update* hint is missing or its skill cannot be loaded;
- a hotfix has not exactly one environment, no `base_url`, or a `base_branch` other than its
  `branch`;
- a hotfix has no development environment, or its `branch` is production's.

Plan the listed updates with the update skill and its checks; a hotfix plan names both environments.

## bb-state-working

### bb-phase-work

Hotfix: `forge_fetch` with the development branch in `branches`, then
`git log <ref> --grep='^ref:<identifier>$'` on `origin/<base_branch>` and on the development
branch. Found on production: build nothing, continue at deliver step 2. Found on both: at step 5.

Apply exactly the listed updates with the update skill and commit.

### bb-phase-deliver

A chore uses the frame's delivery. A hotfix replaces it and the frame's merge:

1. `forge_push`, `forge_pr_upsert` into production, `forge_checks` until `overall` is `success`,
   `forge_merge`. Then `forge_push` again: the merge may have deleted the branch.
2. Watch the merged SHA's deploy (`forge_checks`, `ref` that SHA), then expect HTTP 200 from
   `<base_url>/user/login`.
3. Only then swap production for the development environment in one `bakers_ticket_update`
   (`environments_add`, `environments_remove`); the `target_branch` read back must be its `branch`.
4. `forge_pr_upsert` the same branch, `forge_checks` until `success`, `forge_merge`.
5. Swap production back: the ticket records where it deployed.

Pending, failed, conflicting or refused: publish an honest `summary` that says what production
already has; STOP in working. A rerun does only the missing steps.

### bb-phase-transition

Hotfix: review is mandatory.

## bb-state-review

### bb-phase-work

Every listed update is in, and the update skill's checks passed. Hotfix: both merge requests are
merged from one branch, production first, and the target responds.

### bb-phase-transition

Hotfix: nothing is left to merge. On `OK`, `done`.
