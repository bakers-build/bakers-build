# Manual test report

Read when a criterion has steps a person could walk, at validate and at review.

## Walk

Working drafts the steps of the `testing_instruction`. Carry out each one yourself as its named
[test account](preview-links.md#project-links), web steps under [browser](browser.md), at the
revision you hand over. After a fix, walk the affected steps again.

A missing account or tool leaves its step `not tested: <reason>`. A failed or untested step keeps
its criterion from passing, unless other evidence covers the whole criterion; name that evidence in
the criterion's *Observed*.

What no agent can check, such as opening a file in Excel, becomes the person's check in
*Next action*, with its deadline. Your result never replaces the person's acceptance.

## Report

Open with revision and environment, then one row per step, failed and untested first:

```markdown
| Step | Seen | Result | Criterion |
|---|---|---|---|
| north-lead: open Invoices, choose Export CSV | invoices.csv with 12 rows | passed | Export button (AC1) |
```

*Result* uses the words of the [outtake](outtake.md). *Seen* is what appeared, not what was expected.

## Review

Copy every row of working's report, worded for the reader. Open with its source and revision and what changed since. Repeat a
step only for a rerun reason of `@bakers-build/bb-verdict`; name the step, the reason and the new
revision. A result that contradicts working's states why.
A wrong or outdated step is a finding in `review`; the stored `testing_instruction` stays as it is.
