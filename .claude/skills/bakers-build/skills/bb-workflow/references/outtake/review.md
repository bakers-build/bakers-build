# Outtake at review

Everything working shows, in full, never as a link.

- **Next action**:
  - `OK`, `verdict` or `merge` waits: one decision covering the gates that wait. Name the checks due
    before the merge, the suites that run only after it, and offer a follow-up ticket for open findings.
  - `OK`, label passes both: a person's open check is their task, the merge waits; else nothing, it follows.
  - `Not OK`, no label or a waiting `criterion` gate: that decision, with any proposed wording; else
    nothing, and what the next run repairs.
- **Outcome**: verdict `OK` or `Not OK`, head.
- **Problems**: findings in words: location, cause, repair.
- **Criteria**: a result differing from working's states why.
- **Automated tests**: reused results keep their revision.
