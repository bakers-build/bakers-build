# Billing tools

The billing tools are called like any other [bakers tool](/cli/tools#tools). `bakers tools` lists them for every signed-in identity, but only workspace leads can use the sheet tools, and only people who may edit the project the account tools (leads read there too); anyone else gets "not found".

| Tool | Arguments | Result |
|---|---|---|
| `bakers_billing_sheet_create` | `account`, `from`, `to`; optional `worklogs`, `fees`, `note` | Drafts a billing sheet. `fees` takes keys of [fees ready to bill](#fees); with `worklogs: []` the sheet holds fees only |
| `bakers_billing_sheet_update` | `sheet`; optional `add`, `remove`, `add_fees`, `remove_fees`, `note` | Changes a draft |
| `bakers_billing_sheet_read` | `sheet` | A sheet with its totals, amount and `fees` (`key`, `label`, `amount`) |
| `bakers_billing_sheet_list` | `workspace`, `project` or `account`; optional `state`, `from`, `to`, `limit`, `offset` | The sheets you manage |
| `bakers_billing_sheet_bill` | `sheet`, `external_reference` | Marks the sheet billed and locks its worklogs |
| `bakers_billing_sheet_void` | `sheet` | Voids the sheet and releases its worklogs and fees |
| `bakers_worklog_billing_list` | `account`, `from`, `to` (inclusive); optional `status` (`open`, `draft`, `billed` or `all`; default `open`), `limit`, `offset` | The account's recorded and approved worklogs, each with its `state`, `billing_status` and sheet number |
| `bakers_billing_hours` | `workspace`, `from`, `to` (inclusive); optional `project` | Hours per billing account and project in seconds: `hours`, `open`, `draft` and `billed`, as the billing report counts them. `hours` minus the other three is non-billable time |

## Billing accounts

| Tool | Arguments | Result |
|---|---|---|
| `bakers_billing_account_read` | `account` or `project` (key or UUID) | The account, or all of the project, with its terms, `total` and `fees` |
| `bakers_billing_account_update` | `account`; any of `billing_type`, `fee_kind`, `fixed_fee`, `fee_planned`, `month_first`, `month_last`, `hourly_rate`, `budget_kind`, `budget_value`, `budget_resets_monthly`, `milestone_fees` | Changes terms and fees; omitted terms stay, `""` clears one, and a new type or kind of fee clears what it cannot carry. An account with a draft sheet cannot become non-billable: bill or void the sheet first. `milestone_fees` (`[{milestone, fee}]`, milestone by name or UUID) replaces the whole list |
| `bakers_billing_account_release` | `account`, `fee`; optional `take_back` | Releases a fee for billing, or takes the release back |

`total` and each fee carry `budget`, `recorded_seconds`, `recorded_amount`, `remaining`, `ready_seconds` and `ready_amount`: money in cents, time in seconds. Without an hourly rate, amounts of time are `null`. Recorded are recorded and approved worklogs that are not voided. For Time & Materials, ready is what no billed sheet holds, drafts included; non-billable time is never ready and has no amount.

### Account list

The project's **Billing** tab lists the active accounts for those who may edit the project, the default first, then by name: type, terms, recorded amount and hours, and budget left. A row opens the account's page. The second line counts the tickets with recorded time. Archived accounts are in a collapsed section below, and **Add account** creates one.

### Account page

`/<workspace>/project/<project>/accounts/<id>` shows those who may edit the project the same figures as the list and the tools, with the course over time and each person's total. "—" means no rate or budget is set; red marks an exceeded budget. With a monthly reset or a monthly fee, the key figures cover the current month. A month is as finished as its least finished time: Open, then Draft, then Billed. **Edit** opens the account's dialog, **Release** releases a fee and records you and the time. **Make default** books every ticket without its own account here; an account linked to tickets does not offer it. **Archive** ends new bookings and keeps the old ones; the default does not offer it. An archived account offers none of these.

### Fees

A fixed-fee account has one kind of fee, and each fee a key:

| `fee_kind` | Fees | Key | Ready to bill |
|---|---|---|---|
| `single` | One fee | `single` | Once released |
| `milestones` | One per [milestone](#milestones) of the project | `milestone:<uuid>` | Once released |
| `monthly` | The same fee each month from `month_first` to `month_last` | `month:YYYY-MM` | Once the month has ended, in the site's time zone |

The fees are the account's budget; the hourly rate only measures how much of it the recorded time uses. A planned day releases nothing. A released fee cannot be changed until its release is taken back, and a fee on a draft or billed sheet neither: void the sheet first. A fee is on at most one draft or billed sheet. A new monthly fee applies to months not billed yet.

How lead work uses sheets, and what open, draft and billed hours are, is in [Record time](/get-started/daily-work/record-time#billing-sheets).

## Milestones

A milestone is a named goal of a project with an optional planned day. A ticket has at most one, of its own project; without one it works towards its nearest ancestor's.

| Tool | Arguments | Result |
|---|---|---|
| `bakers_milestone_list` | `project` (key or UUID) | `uuid`, `name` and `date` of each milestone |
| `bakers_milestone_create` | `project`, `name`; optional `date` (`YYYY-MM-DD`) | Creates a milestone |
| `bakers_milestone_update` | `project`, `milestone` (name or UUID); `name`, `date` or both | Changes a milestone; `date: ""` clears the day |
| `bakers_milestone_delete` | `project`, `milestone` | Deletes a milestone and clears it on its tickets; one with a fee on a billing account stays |

Reading follows the project; writing needs edit access to it. `bakers_ticket_update` sets a ticket's `milestone` by name or UUID, and `""` clears it. Ticket read and update return `{uuid, name, date, inherited}`; `inherited` marks an ancestor's milestone.

## Billing status

Its billing sheet sets a worklog's billing status; only `non_billable` is chosen by a person:

| Status | Worklogs |
|---|---|
| `open` | On no billing sheet: the hours still to be billed |
| `non_billable` | Marked **Non-billable** in the web app; `bakers_billing_sheet_create` leaves them out by period and refuses them by UUID |
| `draft` | On a draft sheet |
| `billed` | On a billed sheet |

Billing hours are recorded and approved worklogs that are not voided; proposals never count. **Hours** in Insights → **Billing report** is Open + Draft + Billed + Non-billable; the table has no column for non-billable time, only the figure above it. Open there means billable and on no sheet: all time on a **Non-billable** account counts as non-billable, whatever its worklogs say. `bakers_billing_hours` returns the same figures.

The **Billing** filter of every time view, `bakers_worklog_billing_list` and `bakers_worklog_list`'s `billing_status` (your own worklogs) read the worklog's own status instead, so they list time on a non-billable account as `open` unless it is marked **Non-billable** itself.

## Booked time on your projects

`bakers_worklog_report` needs no billing management: anyone may call it, and it reads only the projects they can read.

| Tool | Arguments | Result |
|---|---|---|
| `bakers_worklog_report` | `from`, `to` (inclusive, at most 378 days); optional `project` (key or UUID), `limit` (1–50), `offset` | Everyone's billing hours as worklogs, by date: `date`, `seconds`, `state`, `project`, `ticket`, `person`. No descriptions, rates or sheets. A `project` you cannot read gets the same refusal as an unknown one |
