# Working

## references

Read in order at the consuming step; skip unmet conditions.

always: read-ticket.md, tools.md, working.md, entry-guard.md
if ticket read fails: read-ticket-troubleshooting.md
if needed comments missing: comment-context.md
if a write fails: write-recovery.md
if qualification entry guard fails: return-to-qualification.md
if acceptance is absent, lacks IDs or names, or changes: acceptance-update.md, acceptance.md
if a check needs a running environment: results.md, verify.md, tools.md
always: boundaries.md, prior-art-build.md, forge.md
if forge tools absent at an operation: forge-fallback.md
if a browser path is selected: browser.md
if manual steps exist: manual-test.md
always: evidence.md, results.md, delivery.md, ticket-writes.md, transition-ticket.md
if a preview is available: preview-links.md
always: reader.md, outtake.md, outtake/working.md, coding-gate.md
if asking for done/cancel confirmation: retrospective.md
if named retrospective causes: retrospective-evidence.md
if rating/reason supplied: retrospective-write.md
if measurements supplied: measurement.md
if merge to done is explicitly authorized: merge.md
if merging without tools: merge-fallback.md
after a merge: outtake/done.md
if ticket has an origin: origin-status.md

## read

Make the working comment calls under [read ticket](read-ticket.md), then apply
[entry guard](entry-guard.md).
Resume confirmed scope/test plan; criteria from the newest `acceptance`;
absent or incomplete: [acceptance update](acceptance-update.md).

## provision

Apply frame Provision for runtime checks; [results](results.md) owns missing-persona handling.

## work

Apply [boundaries](boundaries.md), then [remote base check](prior-art-build.md).
On prior_art_hit report candidate and ask build anyway/fold/drop; stop before building,
publication or transition. Otherwise call recipe skills with approved inputs/seams on the
existing isolated branch, using subagents where prescribed; stop before method review.

## validate

Run matching WORKFLOW.md rows and confirmed functional checks, recording [results](results.md).
Use [verify](verify.md) for runtime execution, [browser](browser.md) for selected browser paths and
[manual test](manual-test.md) to walk the testing instruction.
Fix within scope; GREEN needs command/observation/revision per AC ([coding gate](coding-gate.md)).

## deliver

Commit/push/resolve MR under [delivery](delivery.md), preserving blockers in records.

## outtake

Issue required test_as logins via project hint. Via [ticket writes](ticket-writes.md), only once deliver succeeded (an MR exists), publish
testing_instruction for the [reader](reader.md), in Markdown: what changed, steps, one login entry point per test_as
persona, the preview's entry point if one runs; omit missing items, never invent them. Request each
of its entry points with `link(…, save: true)`, which stores it on the ticket.
Tunnel user and password stay in the *Share services* card; leave them out of every comment. Then coding:
confirmed scope IDs, base/head, MR, per-AC evidence/logins. Render [outtake](outtake.md), publish
identical summary and print, also when blocked or restricted to working.

## transition

Apply [coding gate](coding-gate.md).
