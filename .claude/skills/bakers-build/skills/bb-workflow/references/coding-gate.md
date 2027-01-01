# Coding gate

At working transition, coding handoff and printed/published summary already exist.

1. GREEN: every AC is PASS, or PARTIAL whose missing part only a person can check; that check becomes
   the person's task before the merge. Else stay working.
2. Ask one decision, the outtake's *Next action*: confirm summary and MR, and the destination per recipe
   type slot; stop for the answer, except re-entry below. Mandatory review: offer review only. Optional:
   recommend review or done with reason, offer both; with a person's check open, ask to do it before answering done. Confirming the summary alone chooses no destination.
   Done needs explicit concrete merge authorization ([boundaries](boundaries.md)),
   [merge](merge.md) using ticket's `identifier` field and Caller handoff **before** [transition](transition-ticket.md).
   Failed gate stays working, never done. Working→plan is recovery for wrong/missing plan/diagnosis,
   not a finished-build choice.
3. No explicit choice (silence, decline, ambiguity, unattended) stays working and STOP after handoff/
   summary. A transition dispatches the next run and waits for a human.
4. User restriction to working skips this gate: ask nothing, transition nothing.

## Re-entry exception

Replace 2–3 only when state is working, newest review comment contains `Status: **Not OK**`, all
applicable ACs reached GREEN, and no working-only restriction. Publish authorized
[origin status](origin-status.md) if present, transition once to review and STOP, even unattended:
the human's earlier verdict chose re-entry. Destination is review alone; done still needs merge
authorization. RED or newest OK verdict uses ordinary steps.
