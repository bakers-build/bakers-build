# Qualification

## references

Step order; skip unmet conditions.

always: read-ticket.md, tools.md, reader.md, qualification.md
if ticket read fails: read-ticket-troubleshooting.md
if needed comments missing: comment-context.md
if a write fails: write-recovery.md
always: prior-art-search.md, prior-art-build.md, forge.md
if forge tools absent: forge-fallback.md
if asking for cancellation confirmation: retrospective.md
if cancellation reason supplied: retrospective-write.md
if a published criterion changes: acceptance-update.md
always: classify.md, ticket-writes.md, acceptance.md, results.md, agent-choice.md, outtake.md, outtake/qualification.md, evidence.md, transition-ticket.md
if ticket has an origin: origin-status.md

## read

Frame context is complete; no comment call. Recipe waits for classification.

## provision

none

## work

1. [Prior-art search](prior-art-search.md) before Git. On hit publish/transition nothing; report
   candidate and ask [reader](reader.md): continue/combine/close. Close uses [transition](transition-ticket.md), not closed.
2. [Remote base check](prior-art-build.md): stop on hit or error; retain both searches' evidence
   and checked revision for the handoff.
3. [Classify](classify.md).
4. With an origin, read its issue through [tool discovery](tools.md#choose-an-operation). No tool:
   claim no origin read, record the gap in *Problems*, ask the requester for its title's conditions.
5. [Acceptance](acceptance.md) › Gate each criterion. Name [test personas](results.md).
6. [Agent choice](agent-choice.md).
7. Propose an unset `time_estimate` (duration, why); keep a set one unless the human asks to replace it.

## validate

none

## deliver

none

## outtake

Via [ticket writes](ticket-writes.md) publish `acceptance`, the full [list](acceptance.md), then
`qualification`: Outcome, its link and tally, Out of scope, Handoff metadata: out_of_scope (explain if none); recipe/type/method reason;
reproduction (bug condition else not_required); scenario_required (runtime browser path);
test_as (personas/expected views or no login needed); time_estimate; searched terms, each prior-art outcome/
evidence/SHA; increasing handoff_version superseding older ones.
Then render [outtake](outtake.md), publish separate summary and print.

## transition

Obtain/reuse handoff approval, then write a proposed estimate (seconds) by `bakers_ticket_update`
and verify the returned `time_estimate`;
authorized [origin status](origin-status.md) to plan if origin;
[transition](transition-ticket.md) once to plan with readback. STOP before destination work.
