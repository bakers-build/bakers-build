# Transition a ticket

Require caller ticket/destination; refresh current state under [read ticket](read-ticket.md).
Union links by URI, preserve existing, discard placeholders, reject new pipeline/CI URLs (`/-/pipelines/`, `/pipelines/`, `/-/jobs/`,
`/actions/runs/`). From working onward MR is required.
Eligible done/cancelled: first [retrospective](retrospective.md), with completed/skipped collection.

## State write

Call with caller's state and optional added links. Refusal stops; choose no alternate destination
or subsequent work. Separately `bakers_ticket_read` verifies state and preserved links; write result
is not readback. Uncertain: [write recovery](write-recovery.md).
