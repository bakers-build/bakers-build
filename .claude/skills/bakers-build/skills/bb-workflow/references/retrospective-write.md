# Persist retrospective

Read at every close of a feature, bug or chore ticket, after the [proposal](retrospective.md). Order:
merge and done outtake, metric, `retro`, label, state write; the last can end write access.

1. **Metric**, only for an explicit answer: [measurement](measurement.md) with
   `../../bb-verdict/measurements/definitions/job-rating.json` and the answered number. A proposal
   alone writes no row.
2. **Comment** of type `retro` via [ticket writes](ticket-writes.md), one per close: none if a
   `retro` newer than the verdict exists.
3. **Label** `retro`, confirmed or not: `bakers_ticket_update` `labels_add`, unless the metric added it.

```markdown
## Retrospective

<rating line>

<reason in one or two sentences; what the person said, quoted>

### Facts

### What went well

### Problems

- Environment: <problem, number, cost; or none>
- Work: <problem, number, cost; or none> Likely cause (assumption): <cause>

### Improvements

1. <most useful first>
```

The rating line is one of, with the [level text](retrospective.md#propose) verbatim:

- `Proposed rating: 3 — <level text> Not confirmed.`
- `Rating: 3 — <level text> Confirmed by <name>.`
- `Rating: 4 — <level text> Corrected by <name>; proposed: 3.`

Every section stays; an empty one says `None.` Improvements are offered as follow-up tickets; create or
carry out one only when a person asks.

**Cancelled**, once a reason is given: under the heading only `Cancelled — no rating.` and
`Reason: <reason>`; no metric.

A failed write is reported with what persisted and blocks nothing: the authorized close goes on.
Reconcile an uncertain create under [write recovery](write-recovery.md) before any retry.
