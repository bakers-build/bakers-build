---
name: bb-recipe-prepare-time
description: Recipe for tickets of type chore — prepare the assignee's time proposal for a date range named in the ticket, with bb-prepare-time as method.
---

# Prepare time from a ticket

`@bakers-build/bb-prepare-time` is the method. Each slot names the part of it to run and what the
ticket replaces; everything else is the method's.

The ticket supplies the method's inputs: its description the inclusive date range and, optionally,
a timezone, a total per day, and activities or notes; its assignee is the **employee**. A run whose
own user is someone else proposes nothing and stops, naming both. Ask only when no date range can
be determined; every other missing value takes the method's fallback.

## bb-gates

| Type | Gates |
|---|---|
| chore | default |

## bb-state-qualification

### bb-phase-work

The criteria are the date range and a reviewable proposal for it. Confirm the date range alone.

## bb-state-plan

### bb-phase-work

Run the method's *Resolve sources* and *Suggest, confirm, reconcile* up to the consolidated
question. Leave it unasked: the plan's approval answers it. An isolated run cannot load the
evidence; continue with what the description supplies.

### bb-phase-deliver

One `plan` comment, no `spec` or `test`: the resolved inputs and the method's suggestion per day,
its rows numbered, unallocated time in its own list. Its approval confirms the rows.

### bb-phase-outtake

The method's capacity rows and week totals. Evidence not loaded: lead *Problems* with **Time
evidence is not readable in this isolated run: name the activities in the description, or run the
ticket without isolation.**

## bb-state-working

### bb-phase-work

A time proposal builds nothing: skip the remote base check. The approved rows are the newest
approved `plan` comment's.

1. Run the readback of the method's *Publish and link* over the range first.
2. Every approved row already there as a `proposed` row of one Submission, matched by date,
   duration and description: propose nothing, that Submission is the result.
3. Only some rows there, or another proposal of this ticket still open: propose nothing; stop,
   naming the Submission link to discard first.
4. Otherwise run *Publish and link* with the approved rows: `source_system` `bakers-ticket`,
   `source_key` `<identifier>:<work_date>:<row>`, `source_version` the plan comment's id.

No approved rows: propose nothing and say so; there is no link.

### bb-phase-deliver

No commit and no merge request. One `result` comment: what *Publish and link* returns.

### bb-phase-transition

Review is mandatory.

## bb-state-review

### bb-phase-work

No code review. Repeat the readback of *Publish and link*; the verdict carries its link and
totals. `OK` means the approved rows exist once, as one Submission of the employee; rows the
employee edited or saved since stay `OK`.

### bb-phase-transition

Nothing is left to merge. On `OK`, `done`.
