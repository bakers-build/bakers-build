---
name: bb-recipe-prepare-time
description: Recipe for tickets of type chore — prepare the assignee's time proposal for a date range named in the ticket, with bb-prepare-time as method.
---

# Prepare time from a ticket

Load `@bakers-build/bb-prepare-time` in every state: it is the method. The sections below replace
its questions and its report. The description supplies the inclusive date range and, optionally, a timezone, a total per
day, and activities or notes. The **employee** is the ticket's assignee: a run whose own user is
someone else proposes nothing and stops, naming both. Missing values fall back to the profile
timezone and the work schedule. Ask only when no date range can be determined. An isolated run cannot load
the method's evidence: supplied activities still allocate, the rest stays unknown. Proposed time stays
unbooked: the employee saves it at the review link.

## bb-gates

| Type | Gates |
|---|---|
| chore | default |

## bb-state-qualification

### bb-phase-work

The criteria are the date range and a reviewable proposal for it. Confirm the date range alone.

## bb-state-plan

### bb-phase-work

Follow the method up to its consolidated question; the plan's approval answers it. Supplied
activities and totals are allocations. Suggested shares carry their evidence. Unsupported shares
stay unallocated.

### bb-phase-deliver

One `plan` comment, no `spec` or `test`: employee, range, timezone, supplied activities and
totals; per day its rows (date, minutes, description, assignment) with their evidence; unallocated
time in its own list. Its approval confirms the rows as the allocation.

### bb-phase-outtake

The method's capacity row per day: schedule, recorded, existing proposed, new proposed and
unallocated minutes, then the week totals. Evidence not loaded: lead *Problems* with **Time evidence
is not readable in this isolated run: name the activities in the description, or run the ticket
without isolation.**

## bb-state-working

### bb-phase-work

A time proposal builds nothing: skip the remote base check. The approved rows are the newest
approved `plan` comment's.

1. Read `bakers_worklog_list` over the range to its last page.
2. Every approved row already there as a `proposed` row of one Submission, matched by date,
   duration and description: propose nothing, that Submission is the result.
3. Only some rows there, or another proposal of this ticket still open: propose nothing; stop,
   naming the Submission link to discard first.
4. Otherwise publish the approved rows in one `bakers_worklog_propose` call: `source_system`
   `bakers-ticket`, `source_key` `<identifier>:<work_date>:<row>`, `source_version` the plan
   comment's id. Then run the method's readback.

No approved rows: propose nothing and say so; there is no link.

### bb-phase-deliver

No commit and no merge request. One `result` comment: the `/time/submission/{uuid}` link, entry
count, totals per day and per week, everything unresolved, and that nothing is booked.

### bb-phase-transition

Review is mandatory.

## bb-state-review

### bb-phase-work

No code review. The verdict is the link and the totals from a fresh readback. `OK` means the
approved rows exist once, as one Submission of the employee; rows the employee edited or saved
since stay `OK`.

### bb-phase-transition

Nothing is left to merge. On `OK`, `done`.
