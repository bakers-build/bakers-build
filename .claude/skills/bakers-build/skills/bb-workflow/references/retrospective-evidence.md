# Retrospective evidence

Read for every proposed rating.

| Fact | Source |
|---|---|
| Runs per state; failed and cancelled | `bakers_run_list`, following next_offset to null: `state_at_start` and `state` |
| Returns from review | `review` comments with `Status: **Not OK**`; working runs also count retries |
| Findings | `review` comments |
| Criteria the review refuted | passed in working's `summary` or `coding`, not in the review |
| A person's corrections | `comment` and `review` bodies, this session |
| Execution problems | every `summary` under that heading, other handoffs that name one, this run's own notes |

Read all bodies of `summary`, `coding`, `review` and `comment` (`bakers_comment_read`), not only the newest.

- The same problem in several runs stands once, with its number.
- A failed or cancelled run often leaves no comment: its reason is "not available" unless a record names it.
- An unreadable, denied or partial source is "not available", never 0.
- Runs and people can post under one account: tell a correction by its content; if unclear, mark it as
  an assumption.
- Facts are counted or quoted. A cause no record proves is marked `Likely cause (assumption):`.
