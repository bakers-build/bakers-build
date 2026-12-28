# Record time

**Your agent proposes hours; you review and save. Only saved time counts.**

**You need:** permission to record time on the selected project, normally Contributor rank in its workspace.

1. **Ask your agent.**

   ```text
   Propose my attributable activities for this week with concrete durations, then give me the review link.
   ```

   Mention holidays and illness. Only you see the **proposal**; it books nothing.

2. **Review it.** The link opens its week in **My time** and names any others. Dashed cells are proposed. Adjust durations (`1:30` is ninety minutes).

3. **Save or discard.** **Save** above a day records it, **Save week** the week shown. A wrong cell stops the save. **Discard** drops a day's proposed entries, **Undo** restores them. **Discard proposal** removes everything proposed, for good.

   A numbered cell holds several entries. Save typed hours, then open it: **Apply** stores all changes; proposed entries stay proposed. **Details** show a proposed entry's source; **Remove entry** drops it for good.

4. **Submit week** closes the saved week.

5. **Add time yourself.** **Record time** (the plus button) adds an entry. Its billing account comes from project or ticket, or you choose.

## Where you see your time

| View | Shows |
|---|---|
| Account → **Time** | Your hours in all workspaces |
| **My time** | Your hours in this workspace, by day or week |
| Team → **Time** | The team's recorded hours; team leads only |
| Project → **Time** | Your hours on the project, plus your team's if you lead it |

## Your schedule

Under Account → **Schedule** you enter your usual hours per weekday; `0:00` means a day off. Your agent plans proposals with them (see [time evidence](/addons/track)), up to an optional daily cap. Only you see the page.

## Non-billable time

**Non-billable** entries count as your time and against an hours budget, never as Open or on a billing sheet.

## Billing sheets

Workspace leads group one billing account's recorded time into a billing sheet, billed under Insights → **Billing sheets** or Project → Billing → **Billing sheets**.

Filter the list by state, billing account and the year in the sheet number. Above it: **Draft** is the amount of all drafts, **Billed in** the year what you billed in it, **Ready to bill** the time and fees not billed yet, drafts included. They follow the account, not the state, and name accounts without a rate instead of counting them as 0.

Open a sheet to see its hours and amount by ticket, then:

- **Bill** asks for the invoice number as reference and locks the sheet's entries.
- **Void** frees them for another sheet. The voided sheet keeps its hours and amount and cannot be reopened.

[Fixed fees](/cli/billing-sheet-tools#fees) go on sheets too. Time counts for its ticket's **Milestone**.

All time views filter by [billing status](/cli/billing-sheet-tools#billing-status): Open (on no sheet), Draft or Billed.

## Who sees what

| Who | Sees your entries | Edits them |
|---|---|---|
| You | All, including proposals | Proposed and recorded entries, while you may record |
| A lead of your team | Recorded entries in that team's workspace | Unbilled recorded entries, not their project; you see changes |
| Anyone else | No | No |

Approved entries are read-only. Managing billing accounts opens nobody else's hours.

**Done when:** your saved entries match your work.

**Next:** check totals in **My time**.
