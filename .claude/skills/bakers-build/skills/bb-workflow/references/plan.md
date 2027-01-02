# Plan

## references

Read in order at the consuming step; skip unmet conditions.

always: read-ticket.md, tools.md, reader.md, plan.md, entry-guard.md
if ticket read fails: read-ticket-troubleshooting.md
if needed comments missing: comment-context.md
if a write fails: write-recovery.md
if qualification entry guard fails: return-to-qualification.md
if reproduction needs runtime: results.md, verify.md, tools.md
always: boundaries.md
if a browser path is selected: browser.md
if recording checks: results.md
if criteria change: acceptance-update.md, acceptance.md
always: evidence.md, ticket-writes.md, outtake.md, outtake/plan.md, transition-ticket.md
if ticket has an origin: origin-status.md

## read

Make the plan comment calls under [read ticket](read-ticket.md), then apply
[entry guard](entry-guard.md).

## provision

Runtime-dependent bug reproduction uses the frame's Provision rule; otherwise none.

## work

Apply [boundaries](boundaries.md); run recipe method with the newest `acceptance`'s criteria. Prepare selected [browser paths](browser.md) only when needed.

## validate

For bugs record real pre-fix RED under [results](results.md); otherwise none.

## deliver

Publish complete `spec`, `plan`, `test` via [ticket writes](ticket-writes.md). Bugs publish cause
and observations as `debug_diagnose` instead of spec. Test plan uses approved seams/reused coverage, separating Project checks/Functional validation.
Per check: type, rationale, command/path, expected RED/GREEN, evidence to report.

## outtake

Render [outtake](outtake.md), publish `summary`, print it.

## transition

Obtain the one decision on the proposal (bugs: cause, fix direction, verification); reuse covering
approval, including explicit authorization from a loaded label. Without approval stop in plan. Otherwise record confirmed comment IDs, publish
authorized [origin status](origin-status.md) if origin exists, [transition](transition-ticket.md)
once to working, verify readback and STOP.
