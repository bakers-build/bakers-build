---
name: bb-recipe-prepare-time
description: Recipe for tickets of type chore — prepare the assignee's time proposal for a date range named in the ticket, with bb-prepare-time as method.
---

# Prepare time from a ticket

`@bakers-build/bb-prepare-time` is the method. Each slot names the part of it to run and what the
ticket replaces; everything else is the method's.

The **employee** is the ticket's assignee: a run whose own user is someone else proposes nothing
and stops, naming both. Ask only for a missing date range.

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
question. Leave it unasked: the employee answers it at the review link, so the suggestion's rows count as
resolved. An isolated run cannot load the
evidence; continue with what the description supplies.

### bb-phase-deliver

One `plan` comment, no `spec` or `test`: the resolved inputs and the method's suggestion per day,
its rows numbered, unallocated time in its own list.

### bb-phase-outtake

The method's capacity rows and week totals. Evidence not loaded: lead *Problems* with **Time
evidence is not readable in this isolated run: name the activities in the description, or run the
ticket without isolation.**

## bb-state-working

### bb-phase-work

A time proposal builds nothing: skip the remote base check. Run the method's *Publish and link*
with the rows of the newest `plan` comment; it reconciles a repeated run. No rows: propose nothing
and say so.

### bb-phase-deliver

No commit and no merge request. One `result` comment: what *Publish and link* returns.

### bb-phase-outtake

The acceptance is the run's one question for the employee: do these times fit, at the review link?
Nothing is saved: the employee refines them and chooses **Save time** there.

### bb-phase-transition

Review is mandatory.

## bb-state-review

### bb-phase-work

No code review. Repeat the readback of *Publish and link*; the verdict carries its link and
totals. `OK` means the plan's rows exist once, as one Submission of the employee; rows the
employee edited or saved since stay `OK`.

### bb-phase-transition

Nothing is left to merge. On `OK`, `done`.
