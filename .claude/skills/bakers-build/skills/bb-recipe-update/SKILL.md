---
name: bb-recipe-update
description: Recipe for tickets of type chore or ship — apply the listed updates with the project's update skill; a chore merges into the base branch, a hotfix into production first, then into the base branch.
---

# Update

The ticket lists the updates. The project's WORKFLOW.md `## bb-phase-work` *Update* hint names the
**update skill** that applies them; this recipe owns only branches and merge requests.

A **hotfix** is a `ship` ticket: its one `environments` entry is production (`branch`, `base_url`),
`base_branch` the development branch. Its **back branch** is `<branch_name>-back`.

## bb-gates

| Type | Gates |
|---|---|
| chore | default |
| ship | default |

## bb-state-qualification

### bb-phase-work

This recipe applies listed updates; a batch of merged work is none. Type `ship` only when they must
reach production first, else `chore`.

## bb-state-plan

### bb-phase-work

Publish a `summary` with the reason and stop when:

- the *Update* hint is missing or its skill cannot be loaded;
- a hotfix has not exactly one environment, no `base_url`, or `target_branch` equals `base_branch`;
- a hotfix runs isolated (`BAKERS_RUNTIME_ISOLATES` is `1`): it can neither start from production
  nor push the back branch. A person adds the label `runtime:system`.

Plan the listed updates with the update skill and its checks.

## bb-state-working

### bb-phase-work

Hotfix: apply the isolation stop again, then `forge_fetch` with `target_branch` and the back branch
in `branches`. When `git log origin/<target_branch> --grep='^ref:<identifier>$'` finds the
production merge, build nothing and continue at deliver step 3. Without own commits on the branch:
`git reset --hard origin/<target_branch>`.

Apply exactly the listed updates with the update skill and commit.

### bb-phase-deliver

A chore uses the frame's delivery. A hotfix replaces it and the frame's merge:

1. `forge_push`, `forge_pr_upsert` into `target_branch`, `forge_checks` until `overall` is
   `success`.
2. Create the back branch at the same commit and `forge_push` it, without a merge request. Then
   `forge_merge` the ticket branch.
3. Watch the merged SHA's deploy (`forge_checks`, `ref` that SHA), then expect HTTP 200 from
   `<base_url>/user/login`.
4. Only then `forge_pr_upsert` the back branch into `base_branch`, `forge_checks` until `success`,
   `forge_merge`.

Pending, failed, conflicting or refused: publish an honest `summary` that says what production
already has; STOP in working. A rerun does only the missing steps.

### bb-phase-transition

Hotfix: review is mandatory.

## bb-state-review

### bb-phase-work

Every listed update is in, and the update skill's checks passed. Hotfix: both merge requests are
merged with the same commits, production first, and the target responds.

### bb-phase-transition

Hotfix: nothing is left to merge. On `OK`, `done`.
