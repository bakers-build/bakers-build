# Time evidence

**Collects your runs, activities and booked time per day, to prepare time entries.**

For employees who prepare their time with the `bb-prepare-time` skill.

## Enable it

Nothing to enable. The command ships with the bakers.build CLI as `bakers track evidence`. The server must provide the `bb_track` worklog endpoint.

## Command

`--from` and `--to` are required dates (`YYYY-MM-DD`). Optional `--timezone` uses an IANA name; `--config` and `--connection` select the signed-in connection.

## Check it works

The command prints JSON with `days`, `weeks`, `worklogs`, `tickets` and `projects`.

::: details Per CLI
```sh
bakers track evidence --from 2026-10-12 --to 2026-10-18
```
:::

## Prepare time from a ticket

A ticket can prepare your proposal. Create a ticket of type `chore`, assign it to yourself and name the date range in its description. A timezone, a total per day and activities or notes are optional; without them the run uses your profile timezone and your schedule. Qualification picks the recipe `prepare-time` and confirms only the date range.

1. **Approve the plan.** It lists what your description supplied and the suggested rows per day with their evidence. Time nothing supports is listed as unallocated and is not proposed.
2. **Open the link.** The result comment carries the review link, the entry count and the totals per day and week.
3. **Save.** Closing the ticket books nothing; **Save time** does.

The ticket must be assigned to the user its conductor runs as: a run for someone else proposes nothing. A run in a sandbox cannot read your work history, so it proposes only what the description names and says so in its summary. Running the ticket again creates no second proposal.

## Good to know

- You can read only your own evidence.
- Dates are inclusive, at most 366 per call. Without a profile timezone, pass `--timezone`.
- `complete: false` and `evidence_gaps` show what is missing. A `null` count means unknown, not zero.
- It only reads. It never starts a timer or books time.

More: [Record time](/get-started/daily-work/record-time).

Package source in a checkout: `bakers-cli/addons/track`.
