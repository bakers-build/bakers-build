# Outtake at review

Self-contained: everything working shows, in full, never as a link.

- **Next action**:
  - `OK`, a person passes `verdict` or `merge`: one decision covering both. Name the checks due
    before the merge, the suites that run only after it, and offer a follow-up ticket for open findings.
  - `OK`, label passes both: nothing; the merge follows.
  - `Not OK`: nothing, and what the next run repairs; a waiting `verdict` or `criterion` gate:
    that decision, with proposed wording.
- **Outcome**: verdict `OK` or `Not OK`, head.
- **Problems**: findings in words: location, cause, repair.
- **Criteria**: a result differing from working's states why.
- **Automated tests**: reused results keep their revision, apart from fresh ones.
