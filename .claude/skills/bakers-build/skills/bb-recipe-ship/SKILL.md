---
name: bb-recipe-ship
description: Recipe for tickets of type ship — bring a frozen batch to one target branch through one merge request.
---

# Ship

The ticket's `environments` entry is the target (`branch`, `base_url`), `base_branch` the source.
`main` is the **release environment**. **Deploy steps** run only for a target with a `base_url`.
WORKFLOW.md's `## bb-phase-work` *Ship* hint names the **version command** and the **npm
package**. Missing ones are **skipped**; plan and summary say which and why.

## bb-gates

| Type | Gates |
|---|---|
| ship | default |

## bb-state-plan

### bb-phase-work

0. Without a ticket environment, add the `bakers_project_read` `environments` entry the ticket
   names **by name** with `bakers_ticket_update` `environments_add`; the readback `target_branch`
   must equal its `branch`. Else stop, naming it.
1. Target equals source: stop.
2. Freeze once: `forge_fetch` (target in `branches`), then the SHA of
   `origin/<base_branch>`; an existing `origin/<branch_name>` keeps its head.
3. Compute the batch between target and frozen SHA; report unresolved identifiers.
4. Read the SHA's pipeline (`forge_checks`, `ref` the SHA).
5. Release environment: the version command's dry run on the SHA gives next version and notes;
   empty: stop. A failed hint rule with a named fix: commit it on `<branch_name>-fix`
   from `origin/<base_branch>`; merge request into `base_branch`, approval merges it, then freeze
   again.

### bb-phase-deliver

One `plan` comment, no `spec` or `test`: target, frozen SHA, batch, gate status, skipped steps
and, on the release environment, version, notes draft with `### Known open issues`, and, for
each open user-facing review finding left out, the reason in words, never a link alone.
Approval authorizes that release and version. Push only a step 5 fix before it.

## bb-state-working

### bb-phase-work

Skip the remote base check. On `branch_name` (`release/<identifier>`):
`forge_fetch`, `git reset --hard <frozen SHA>`, then `forge_push`; `main` merges the frozen commit.

### bb-phase-deliver

1. Open one merge request with `forge_pr_upsert` into `target_branch`, titled
   `chore(release): x.y.z` with the approved version, else `chore(ship): <target branch>`.
   Its body carries `### Upgrade notes` and the plan's `### Known open issues` into the release.
   Call `forge_checks` until `overall` is `success`, then `forge_merge` (`main`: merge commit,
   source kept). No frame merge, no merge back.
2. Pending, failed or refused: publish the `summary`; STOP.
3. Deploy steps: watch the merged SHA's deploy (`forge_checks`, `ref` it), expect
   HTTP 200 from `<base_url>/user/login`.
4. Record the batch, always: `bakers_ticket_update` this ticket only with `referenced_tickets_add`.
5. Release environment: once the `release` job tagged `vx.y.z` on the frozen SHA, link its
   release in `links` once `forge_release_notes` without `body` returns it (unsupported: its page);
   with an npm package, verify `x.y.z` is published.
6. Wrong or incomplete notes, this ticket's own release only: read with `forge_release_notes`, send
   the full `body`, compare the returned text. Review returned only the notes: only this.

### bb-phase-transition

Review is mandatory.

## bb-state-review

### bb-phase-work

Verdict: pipeline green on the merged SHA, batch complete and recorded,
target responding after deploy steps. Release environment, unless skipped: tag
`vx.y.z` on the frozen SHA, forge release linked, npm package `x.y.z` published.

### bb-phase-transition

Nothing to merge. `OK`: `done`.
