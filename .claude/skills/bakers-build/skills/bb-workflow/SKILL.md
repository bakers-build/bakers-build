---
name: bb-workflow
description: Use when executing or authoring bakers.build lifecycle steps — the seven phases, state routing, recipe slots, binding and stop rules.
---

# Running a state

Run seven phases in order: **read, provision, work, validate, deliver, outtake,
transition**. Its state file holds one section per phase and is the only description of its flow.
[Authoring](references/authoring.md).

## Slots

At each phase, the state file's section always runs and owns gates, publication and
transitions. Beside it, the matching **slots** bindingly supply its method:

- the recipe's `<type>:bb-state-<state>` › `### bb-phase-<phase>`, where `<type>` is the ticket's
  `ticket_type`; when that slot is absent, its `bb-state-<state>` › `### bb-phase-<phase>`; else none;
- `WORKFLOW.md` and every loaded runtime guide: `## bb-phase-<phase>`.

## Routing

1. Read complete context through [read ticket](references/read-ticket.md), and
   [reader](references/reader.md) before any question. For each label, load the installed `@bakers-build/bb-label-<label>`, if any, and follow it in every state.
2. Route by state:

   | State | Flow |
   |---|---|
   | `qualification` | [qualification](references/qualification.md) |
   | every other state | the recipe's `bb-state-<state>` section, run in the state file of that name: [plan](references/plan.md), [working](references/working.md), [review](references/review.md) |

   Unreadable state file: stop and name it before any recipe.
3. Qualification loads recipes at work's [classify](references/classify.md), after prior art.
   Other states load `bb-recipe-<name>` from the ticket's `recipe`. Recipe slots and its stop rule
   wait until the recipe is resolved.
4. Apply *Stop rule*, then render [read ticket](references/read-ticket.md) › *Frame the run* and start the state
   file's `## read`.

## Required skills

Recipe sections and hints are **binding**. Load required skills before their work. A slot's own
deliverable, comment, merge or check replaces that phase default. Approval, the coding gate, the verdict and readbacks stay. **Load** means invoke the skill and read its **complete** `SKILL.md`,
then announce it. A hint
may mark a skill **advisory** (skippable; the outtake says so). Only an explicit
user request replaces a required skill; the outtake names the replacement and why.

## Stop rule

**If the recipe, its section for this state, the ticket's type among the recipe's declared types,
an own type's `## bb-gates` row, or a required skill cannot be resolved or read, stop and report the
identifier that failed**, *before* any file edit, commit, comment, confirmation or transition.


## Rules

Load references at the manifest's consuming phase/condition; they do only assigned
writes/routes.

- References route nothing, except [return to qualification](references/return-to-qualification.md)
  (recovery); `@bakers-build/bb-create-ticket` routes a new ticket once.
- Before creation and every qualification, run [prior-art search](references/prior-art-search.md);
  a hit needs a human decision.
- Before writing a ticket, comment or relationship, read [ticket writes](references/ticket-writes.md).
- **Execution problems**: note at once each missing tool or right, blocked host, failed or
  repeated command, long wait, wrong instruction: what happened, known cost, one improvement.
  The [outtake](references/outtake.md) lists them last.
- **Provision**: environment-dependent checks use the `bb-phase-provision` profile through
  [tool discovery](references/tools.md#choose-an-operation). Delegate only that call to a subagent;
  otherwise call directly. Use its base URL. `test_as` accounts and logins follow
  [preview links](references/preview-links.md#project-links) and the `bb-phase-outtake` hint; a
  missing account stays **missing**, never substituted.
