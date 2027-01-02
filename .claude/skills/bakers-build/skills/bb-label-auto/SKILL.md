---
name: bb-label-auto
description: "Use when a ticket labelled `auto` runs, in any state: carry it to done on your own."
---

# Auto

Apply the [label rules](../bb-workflow/references/gates.md#label-rules) first.

The label `auto` passes every [gate](../bb-workflow/references/gates.md) on its own, recipe gates
included, except `no-checks` and the user question and acceptance below, and authorizes every
transition, its origin status and the merge. Decide technical questions yourself and record each decision with its reason under `Decisions` in the handoff.

Ask the user only what is theirs to decide: a choice the confirmed acceptance criteria leave open,
such as what the result looks like or how it behaves. Collect those into one **user question** per
run; decide everything else yourself, a `criterion` cause included.

A **technical problem** is anything technical you cannot resolve, and any unplanned risky change
([gates](../bb-workflow/references/gates.md) › *Risk list*). Report it to the developers with the
error and its output, or the change and its reason, and end the run; it is never a user question.

The user accepts the result once, and only when something was theirs to decide. Then, in `working`
at a GREEN [coding gate](../bb-workflow/references/coding-gate.md), ask for that one **acceptance**:
the decision form of the [outtake](../bb-workflow/references/outtake.md)'s *Next action*, for its [reader](../bb-workflow/references/reader.md), non-technical without a profile: what changed and how to try it at exactly one URL, the entry point or tunnel link from [preview links](../bb-workflow/references/preview-links.md)
or, if nothing runs, the merge request. Work requested changes and ask again. When the criteria
decided everything, record "no acceptance due" with its reason under `Decisions`, and GREEN
transitions to `review`.

In [review](../bb-workflow/references/review.md), the verdict needs no confirmation. `OK` merges
once the handoff holds the user's acceptance or "no acceptance due"; otherwise ask for it. A check only a person can do that is still open holds the
merge: give it to the assignee, or to a reviewer if that is a `service_account`, as their one task and stop; with the acceptance due too, ask one decision that asks to do the check before answering. Any other failed
merge gate goes back to `working` if coding can fix it, and is a technical problem otherwise.
