# Billing sheet tools

The billing sheet tools are called like any other [bakers tool](/cli/tools#tools). `bakers tools` lists them for every signed-in identity, but only workspace leads can use them; anyone else gets "not found".

| Tool | Arguments | Result |
|---|---|---|
| `bakers_billing_sheet_create` | `account`, `from`, `to`; optional `worklogs`, `note` | Drafts a billing sheet |
| `bakers_billing_sheet_update` | `sheet`; optional `add`, `remove`, `note` | Changes a draft |
| `bakers_billing_sheet_read` | `sheet` | A sheet with its totals and amount |
| `bakers_billing_sheet_list` | `workspace`, `project` or `account`; optional `state`, `from`, `to`, `limit`, `offset` | The sheets you manage |
| `bakers_billing_sheet_bill` | `sheet`, `external_reference` | Marks the sheet billed and locks its worklogs |
| `bakers_billing_sheet_void` | `sheet` | Voids the sheet and releases its worklogs |
| `bakers_worklog_billing_list` | `account`, `from`, `to` (inclusive); optional `status` (`open`, `draft`, `billed` or `all`; default `open`), `limit`, `offset` | The account's recorded and approved worklogs, each with its `state`, `billing_status` and sheet number |
| `bakers_billing_hours` | `workspace`, `from`, `to` (inclusive); optional `project` | Hours per billing account and project in seconds: `hours`, `open`, `draft` and `billed`, as the billing report counts them |

How lead work uses sheets, and what open, draft and billed hours are, is in [Record time](/get-started/daily-work/record-time#billing-sheets).

## Billing status

Its billing sheet sets a worklog's billing status; only `non_billable` is chosen by a person:

| Status | Worklogs |
|---|---|
| `open` | On no billing sheet: the hours still to be billed |
| `non_billable` | Marked **Non-billable** in the web app; `bakers_billing_sheet_create` leaves them out by period and refuses them by UUID |
| `draft` | On a draft sheet |
| `billed` | On a billed sheet |

Billing hours are recorded and approved worklogs that are not voided; proposals never count. **Hours** in Insights → **Billing** is Open + Draft + Billed plus non-billable time, which counts in the hours and an hours budget but has no column of its own; `bakers_billing_hours` returns the same figures. The **Billing** filter of every time view and `bakers_worklog_list`'s `billing_status` (your own worklogs) use the same definition.

## Booked time on your projects

`bakers_worklog_report` needs no billing management: anyone may call it, and it reads only the projects they can read.

| Tool | Arguments | Result |
|---|---|---|
| `bakers_worklog_report` | `from`, `to` (inclusive, at most 378 days); optional `project` (key or UUID), `limit` (1–50), `offset` | Everyone's billing hours as worklogs, by date: `date`, `seconds`, `state`, `project`, `ticket`, `person`. No descriptions, rates or sheets. A `project` you cannot read gets the same refusal as an unknown one |
