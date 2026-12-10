# Outtake at working

Read by [the outtake](../outtake.md) for a coding handoff.

- **Success**: cite the coding handoff's AC results and revision under
  [ticket writes](../ticket-writes.md). A RED revision appears only when recorded.
- **Problems**: every `FAIL`, every blocked check, and every test written but not run.
- **Manual review**: per `test_as` account its login
  ([*Test as* or entry point](../preview-links.md#project-links)) and what it should see; a missing
  account stays listed as **missing**. Then the MR link and `base → head`.
- **Next action**: all PASS — the coding gate's concrete question; any FAIL — the fix, with no
  hand-off to review.
