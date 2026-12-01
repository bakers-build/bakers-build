# Record time

**Your agent proposes your hours. You review them and save. Only saved time counts.**

**You need:** permission to record time on the selected project, normally Contributor rank in its workspace.

1. **Ask your agent.**

   ```text
   Propose my attributable activities for this week with concrete durations, then give me the review link.
   ```

   Tell your agent about holidays, illness and other exceptions. Its **proposal** books nothing: only you see it, marked **Proposed**. Agent run duration is not your working time.

2. **Review it.** The link opens a table with activities as rows and dates as columns. Adjust durations in the cells (`1:30` is ninety minutes) and expand a row to change description, project or ticket.

3. **Save.** **Save time** records the whole proposal at once; saving twice never books twice. **Discard proposal** removes it.

4. **Add time yourself.** **Record time** (the plus button) asks for project, optional ticket, date, duration and description. The billing account comes from the project or ticket; you can pick another active account of that project.

## Start it with a ticket

A ticket can prepare the proposal for you. Create a ticket of type `chore`, assign it to yourself and name the date range in its description:

```text
Prepare my time for 2026-11-23 to 2026-11-29.
```

A timezone, a total per day and activities or notes are optional; without them the run uses your profile timezone and your schedule. Qualification picks the recipe `prepare-time` and confirms only the date range.

1. **Approve the plan.** It lists what your description supplied and the suggested rows per day with their evidence. Time nothing supports is listed as unallocated and is not proposed.
2. **Open the link.** The result comment carries the review link, the entry count and the totals per day and week.
3. **Save.** Closing the ticket books nothing; **Save time** does.

The ticket must be assigned to the user its conductor runs as: a run for someone else proposes nothing. A run in a sandbox cannot read your work history, so it proposes only what the description names. Running the ticket again creates no second proposal.

## Where you see your time

| View | Shows |
|---|---|
| Account → **Time** | Your hours in all workspaces |
| **My time** | Your hours in this workspace, by day or week |
| Team → **Time** | The team's recorded hours; team leads only |
| Project → **Time** | Your hours on the project, plus your team's if you lead it |

## Your schedule

Under Account → **Schedule** you enter the hours you usually work on each weekday; `0:00` means a day off. Your agent uses them as a planning total when it prepares your time proposals (see [time evidence](/addons/track)). The optional proposal-day cap is the most time your agent should propose for one day. Nothing is booked, capped or enforced from these values, and only you can open the page.

## Who sees what

| Who | Sees your entries | Edits them |
|---|---|---|
| You | All, including proposals | Proposed and recorded entries, while you retain recording permission |
| A lead of your team | Recorded entries in that team's workspace | No |
| Anyone else | No | No |

Historical approved entries are read-only. Managing billing accounts gives no access to other people's hours.

**Done when:** your saved entries match your work.

**Next:** return to **My time** to check recorded totals or correct an editable entry.
