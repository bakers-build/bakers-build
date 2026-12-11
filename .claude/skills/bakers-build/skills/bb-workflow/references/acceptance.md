# Establish acceptance

Qualification adopts checkable seeded criteria; working publishes a missing `acceptance` index.
Cite qualification comment/AC IDs; write additions/changes in full. Verification resolves the index.
Sources: the ticket's and its origin issue's title, description and comments.
Each title condition, scope limit or exception becomes an AC, or an Out of scope/assumption entry
with its reason. Title and description disagree: ask the requester; adopt no criterion for that
point until answered.
Assign stable AC IDs, covering every implied condition and deduplicated recipe additions:
“As a <role>, I want <feature>, so that <benefit>.” Include passing all matching WORKFLOW.md
validate rows; for bugs include that the reproducible condition no longer reproduces.
[Results](results.md) owns personas.

## Gate each criterion

Judge scope, satisfiability, ambiguity and testability. Narrow disproportionate scope, replace
contradictions/external guarantees, specify observable inputs/results, and name the deciding
observation. `@bakers-build/bb-verdict` owns the defect vocabulary. Preserve passing wording
exactly; for supported rewrites report previous wording and assumptions. Ask or record missing
facts. The passed/rewritten tally rates wording, never implementation success.

Publish index via [ticket writes](ticket-writes.md), type `acceptance`; return ID.
Qualification uses its handoff. No checks, scenarios or destination here.
