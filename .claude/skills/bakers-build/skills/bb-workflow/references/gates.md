# Gates

A **gate** is a named human wait. Without a label a person passes every gate; a
`bb-label-<label>` skill names those its run passes itself. Others wait for a
person, in the session or, under `ticket-question`, on the ticket.

| Gate | State | A person… |
|---|---|---|
| `qualification` | qualification | approves the acceptance criteria |
| `prior-art` | qualification, working | decides on a prior-art hit: build anyway, fold or drop |
| `agent-choice` | qualification | confirms a proposed agent label |
| `plan` (bug: `diagnosis`) | plan | approves spec, plan and test, or the diagnosis |
| `coding` | working | confirms the coding summary and MR, and the destination |
| `result` | working | sees the result at one URL (preview link, else MR) and accepts it |
| `criterion` | any | decides a criterion the run cannot decide |
| `verdict` | review | confirms the review verdict |
| `merge` | review | authorizes the merge |
| `no-checks` | working, review | approves merging the named head SHA without checks |

## Gate sets

| Type | Gates |
|---|---|
| feature, chore | qualification, prior-art, agent-choice, plan, coding, criterion, verdict, merge, no-checks |
| bug | the same, `diagnosis` for `plan` |
| ship | qualification, plan (release and version), coding, merge |
| verification | qualification, plan (the verified set), coding |

A recipe's `## bb-gates` holds one `| <type> | <gates> |` row per declared type. A type above
writes `default`, optionally plus added gates; it removes none. Its own type lists
every gate; a missing row fails the *Stop rule*. A recipe gate reads "a person confirms <what> in
<state>/<phase>" and is named `<recipe>:<gate>`; only `auto` passes it on its own.

## Label rules

Apply them before label skills:

- No label passes `no-checks`, `auto` included.
- `auto` beside one `human-*` label: follow that `human-*` skill alone.
- `human-review` beside `human-accept`: stop and ask which applies.
- Type `ship` or `verification` with a `human-*` label: stop with a question asking for
  `auto` or no label.
- Under a `human-*` label the **confirming person** decides `criterion`, `verdict` and `merge`:
  any reviewer, or the assignee unless `service_account`. Name them; the first answer passes.
  Nobody: ask for a reviewer.

## Risk list

A change to a dependency, the data model, a public interface, authentication, permissions, or
build, CI or deployment configuration. An **unplanned** risky change, one the plan does not name, is
a technical problem under every label: report it and end the run.

## Record

Each `coding`, `review` and `summary` handoff carries `### Gates`, one line per gate decided
since the last handoff; omit it when empty:

```markdown
### Gates

- plan: passed — by run (human-review) — recommendation approve, followed yes
- verdict: rejected — by <person> (comment <id>) — recommendation OK, followed no (<reason>)
```

A person's decision is their own ticket comment, or their session answer recorded by the
run; cite it.
