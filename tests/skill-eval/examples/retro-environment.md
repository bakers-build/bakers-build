## Retrospective

Rating: 4 — Good: minor corrections only; no rework. Confirmed by Rita.

The work needed one wording fix. The 7 runs came from the environment, which does not lower the rating.

### Facts

- Runs: 7 (qualification 1, plan 1, working 4, review 1); failed 3, cancelled 0.
- Returns from review: 0. Findings: 1, repaired in the review. Criteria the review refuted: 0. Corrections by a person: 1, the button's wording.
- Reason of the third failed run: not available.

### What went well

- The tests written in the first working run found no later error.

### Problems

- Environment:
  - Python missing in the isolation, 3 times: two runs failed, the third rewrote the import script for Node in about 20 minutes.
  - The package registry was blocked, once: the install waited 10 minutes for its timeout.
- Work:
  - The button said "Download", the criteria "Export CSV". Likely cause (assumption): the older page was copied.

### Improvements

1. Add Python to the image of the isolation; it caused two of the three failed runs.
2. Allow the package registry in the project's network list.

Each can become a follow-up ticket; none was created.
