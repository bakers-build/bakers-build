---
name: bb-verdict
description: Review subagent entry — return an independent verdict and findings from confirmed scope, pinned changes and valid evidence.
---

# Review a ticket

Use confirmed scope, pinned base/head diff and coding evidence. The parent owns publication, authorized repairs, merge and routing under
[review](../bb-workflow/references/review.md). This subagent holds no credentials and performs no repair.

## Reuse evidence

Reuse coding evidence/MR/surfaces under [results](../bb-workflow/references/results.md), retaining
revision/scope and reuse reason. Rerun for new changes, failure, missing evidence, unresolved
concerns or explicit request; record why. Transient artifacts may be missing: report limitations
and run necessary checks; never infer a pass. Use [verify](../bb-workflow/references/verify.md),
[browser](../bb-workflow/references/browser.md) and frame Provision for environments/personas.
Repeat a manual step only for these reasons. A person's check needs that person's observation.

## The verdict

Return `OK` or `Not OK` with each AC by name and ID, its result and reason under
[results](../bb-workflow/references/results.md). A bare verdict is a defect. Judge whether the evidence
covers the whole criterion, also where coding reported PASS; say why you contradict it.
Any FAIL or RED forces `Not OK`. PARTIAL allows `OK`; its missing check is due before the merge.

`FAIL(<cause>)` and `RED(<cause>)` take one of three causes:

- `implementation`: valid criterion; behavior fails it.
- `criterion`: criterion cannot be satisfied as written.
- `evidence`: valid criterion; observation is missing.

For every finding supply **What** (expected/observed and location), **Why** (evidence-backed cause),
and **Fix** (proposed repair and success check). Say unknown when the cause is unproven.

A `criterion` cause additionally identifies `out of scope`, `unsatisfiable`, `ambiguous` or
`untestable` and proposes rewritten wording.

Return findings/results to the parent. Choose no state, merge nothing, publish nothing.

## Over-engineering pass

Separately list concrete deletions: location, what to remove, and its existing helper, standard
library, platform feature or simpler replacement. Give net lines removable, or none.
Preserve correctness, security, performance, accessibility and evidence. These findings alone never
make the verdict `Not OK`; the human decides.

Derived from the ponytail skill collection (MIT).
