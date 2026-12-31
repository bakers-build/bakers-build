# Changes since the last call

`bakers_change_list` lets a client that keeps its own copy of the data ask only for what is new. It lists the tickets, runs, threads and comments that were added, changed or deleted, in all projects you can read, no matter who wrote them.

1. Call it without `last`. The answer has `full_read: true` and a number `last`. Read everything you need once, after this call.
2. Pass that number as `last` with the next call, and `limit` (1 to 500, default 200) to read more or fewer entries at once. `changes` holds one line per entity: `type` (`bb_ticket`, `bb_run`, `bb_thread` or `bb_comment`), `uuid` and `operation` (`added`, `changed` or `deleted`). Read the entities you keep, and drop the deleted ones.
3. Keep the new `last`. With `more: true`, call again right away, also when `changes` is empty.

Entries are kept for 30 days. `full_read: true` means that the log cannot tell all that you missed: `last` was left out, unknown or too old, or the server was updated. Read everything once more and go on from the new `last`.

- The number is not a time and can skip values. Never calculate with it.
- An entity can come again although you know its current state, for example when it was saved without a change.
- A new or changed comment or run is listed by itself; its ticket is not `changed` by it.
- A ticket moved to another project is `deleted` for readers of the old one and `added` for readers of the new one. Its runs and comments are not listed, so read them with the ticket.
- Projects you gain or lose are not listed. Compare `bakers_project_list`.

## Example

```
bakers tools bakers_change_list
bakers tools bakers_change_list --data '{"last": 4711}'
```

```json
{
  "changes": [
    {"type": "bb_ticket", "uuid": "478de48a-0000-4000-8000-000000000000", "operation": "changed"}
  ],
  "last": 4715,
  "more": false,
  "full_read": false
}
```
