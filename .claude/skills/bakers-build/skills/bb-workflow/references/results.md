# Result records

[Outtake](outtake.md) renders.

| Record | Fields |
|---|---|
| test_as | persona + view/denial, or `no login needed` |
| checks | id, ac_ids, purpose (project/functional), mode (automated/agent/human), persona, environment, rationale, command_or_steps, expected, coverage (permanent/one_off) |
| results | check_id, status (passed/failed/blocked/not_run/reused), persona, environment, observed, revision, evidence |
| deliverables | label, url_or_command, cwd/access |
| manual_review | checks only a person can do, deadline, pending/completed, attributed observation |

Qualification names [test accounts](preview-links.md) with `expect`, anonymous; else ask.
Missing stays missing, never substituted/admin; no web surface: no login needed.
Mode names executor. Authored tests stay not_run; agent walks never replace a person's check.
Reuse keeps original fields/scope/reason. Failed/blocked/unrun/missing checks block ACs unless other
evidence covers the whole AC; human invitations block only when acceptance requires them.

Each AC by name and ID, with reasoning: **PASS**, evidence covers the whole AC; **PARTIAL**, all but a
named part only a person can check, no pass; **FAIL(cause)**/**RED(cause)**, any other gap
`FAIL(evidence)`; **PENDING**, not checked yet. bb-verdict owns causes. Findings: What/Why/Fix + success check.
