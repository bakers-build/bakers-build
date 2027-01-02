# Ticket writes

Use [tools](tools.md): Markdown (`bb_rich`); verify format and resolved type/recipe/labels.
Reviewers/links: `bakers_ticket_update`; state: transition.

## Content and size

For the next reader: open thread, why, next. Cite comments, named ACs, MR/commit/artifact; only
`acceptance` and `summary` repeat in full.
Per line: unneeded → drop; recorded → link; else the minimum.
Keep failures, risks, assumptions, decisions/why, deviations. Mark unverified claims. State formats apply.
Handoffs carry `### Gates` ([record](gates.md#record)).

| Type | Reader: content | UTF-8 bytes |
|---|---|---:|
| qualification | plan: acceptance link, scope/recipe/assumptions | 4096 |
| test, debug_diagnose | working: AC checks/diagnosis | 4096 |
| spec, plan | working: decisions/steps/checks | 6144 |
| coding | review: scope IDs, SHA/MR, AC results/risks | 6144 |
| review | done/working: verdict/findings/repairs | 6144 |
| acceptance | every state: full current criteria list | 6144 |
| summary | human: [outtake](outtake.md) | 6144 |
| retro | human: rating/facts/problems/improvements | 3072 |
| comment/other | named reader: question/decision/fact/test steps | 8192 |
| description | requester/qualification: problem/want/scope | 6144 |

Evidence: **command, one-line observation, immutable commit**; failures add excerpt.
Logs/transcripts/manifests stay in artifacts. Measure before writing.

## Publish a comment

Require authorized ticket/type and readable populated body file. Send unchanged to
`bakers_comment_create`, trailing newlines included. Whitespace-only: no call.
Result id confirms: retain/return, no read/search or other mutation.

Refused, timed out or lost: [write recovery](write-recovery.md) before any retry.
