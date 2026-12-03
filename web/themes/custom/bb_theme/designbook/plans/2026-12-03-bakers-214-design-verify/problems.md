# Problems

- triage: every `triage-*` task received `params.issues: []`; the compare results were not forwarded into the triage scope. The issues were consolidated by hand from the 19 compare-observations results (`out/vr-*.json`) into `out/vt-*.json`, IDs issue-001..issue-026.
- compare: `ticket-detail-body` exceeds the 64 KB query package limit, so both detail references compare against the `ticket-detail-details` region.
- compare: D7 baselines `run-canonical-finished`, `ticket-detail-long-handoff` and `ticket-list-add-action` exceed the 64 KB limit and are not bound; pixel compares outside the plan: finished equal, long-handoff 0.17% (D5 runs badge, fixed Handoffs label), add-action 10.65% confined to the list region.
