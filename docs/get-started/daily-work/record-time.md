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

## Where you see your time

| View | Shows |
|---|---|
| Account → **Time** | Your hours in all workspaces |
| **My time** | Your hours in this workspace, by day or week |
| Team → **Time** | The team's recorded hours; team leads only |
| Project → **Time** | Your hours on the project, plus your team's if you lead it |

## Your schedule

Under Account → **Schedule** you enter the hours you usually work on each weekday; `0:00` means a day off. Your agent uses them as a planning total when it prepares your time proposals (see [time evidence](/addons/track)). The optional proposal-day cap is the most time your agent should propose for one day. Nothing is booked, capped or enforced from these values, and only you can open the page.

## Billing sheets

Workspace leads group the recorded time of one billing account and period into a billing sheet, which they bill under Insights → **Billing sheets** or Project → Billing → **Billing sheets**.

Entries in a billed sheet show a **billed · reference** badge and are locked: no edit, no delete, read-only week cells. Voiding the sheet releases them.

Every entry has a billing status that its sheet sets:

| Status | Entries |
|---|---|
| **Open** | On no billing sheet: the hours still to be billed |
| **Draft** | On a draft sheet |
| **Billed** | On a billed sheet |

Billing hours are recorded and approved entries that are not voided; proposals never count. Open + Draft + Billed is the **Hours** column of Insights → **Billing**.

The **Billing** filter of every time view shows only entries of one status. Agents read the same split through tools: `bakers_worklog_list` takes `billing_status` for your own entries, and leads use `bakers_worklog_billing_list` and `bakers_billing_hours` (open, draft and billed hours per billing account and project) from the [billing sheet tools](/cli/billing-sheet-tools).

## Who sees what

| Who | Sees your entries | Edits them |
|---|---|---|
| You | All, including proposals | Proposed and recorded entries, while you retain recording permission |
| A lead of your team | Recorded entries in that team's workspace | No |
| Anyone else | No | No |

Historical approved entries are read-only. Managing billing accounts gives no access to other people's hours.

**Done when:** your saved entries match your work.

**Next:** return to **My time** to check recorded totals or correct an editable entry.
