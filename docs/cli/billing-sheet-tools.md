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

Every worklog has a billing status that only its billing sheet sets:

| Status | Worklogs |
|---|---|
| `open` | On no billing sheet: the hours still to be billed |
| `draft` | On a draft sheet |
| `billed` | On a billed sheet |

Billing hours are recorded and approved worklogs that are not voided; proposals never count. Open + Draft + Billed equals the **Hours** column of Insights → **Billing**, and `bakers_billing_hours` returns the same figures. The **Billing** filter of every time view and `bakers_worklog_list`'s `billing_status` (your own worklogs) use the same definition.
