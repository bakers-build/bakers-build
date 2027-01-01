# Rejected or uncertain writes

Read when a ticket write is refused, times out or loses its response.

Exit 4: fix schema/retry. Report other failures with ticket/type/cause.
Timeout/lost response: no second call; reconcile by UUID/unique context.
Verify state readback; rejection keeps state, best-effort restores mapped origin while authorized.
Reconcile uncertainty first; report mismatches.

Oversize names type, bytes and this server's limit, which is lower on older servers; nothing was
saved. Shorten to it, never split. In a `summary` shorten the passed manual steps first, then the
observations of passed criteria; *Next action* and open items stay whole. A refused first
`acceptance`: put the criteria into `qualification` instead.
