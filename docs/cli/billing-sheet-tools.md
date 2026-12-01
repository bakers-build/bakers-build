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
| `bakers_worklog_billing_list` | `account`, `from`, `to` (inclusive); optional `status` (`open`, `billed` or `all`), `limit`, `offset` | The account's worklogs, each with its sheet number |

How lead work uses sheets is in [Record time](/get-started/daily-work/record-time#billing-sheets).
