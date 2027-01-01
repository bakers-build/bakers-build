# Establish acceptance

The newest `acceptance` comment is the complete current list, one `- **Short name (AC1):** wording`
per criterion. Publish it before `qualification`, also when description or `spec` holds the criteria;
`qualification` links it. Every later state takes the criteria from it alone.
Changed after this first publication, or incomplete: [acceptance update](acceptance-update.md).

Sources: title, description and comments of the ticket and its origin issue. Each condition,
scope limit or exception in any becomes an AC, or an Out of scope/assumption entry with its reason.
Sources disagree: ask the requester; adopt no criterion for that point until answered.
Assign stable IDs and short names, kept in every later comment, covering every implied condition and
deduplicated recipe additions: “As a <role>, I want <feature>, so that <benefit>.” Include passing all
matching WORKFLOW.md validate rows; for bugs that the reproducible condition no longer reproduces.

## Gate each criterion

Judge scope, satisfiability, ambiguity and testability. Narrow disproportionate scope, replace
contradictions/external guarantees, specify observable inputs/results, and name the deciding
observation. `@bakers-build/bb-verdict` owns the defect vocabulary. Preserve passing wording
exactly; supported rewrites before the first publication keep the seeded ID; report previous wording and assumptions. Ask or
record missing facts. The passed/rewritten tally rates wording, never implementation success.
