### ➡️ Next action

**Decision for Jonas:** do you confirm the verdict OK, and may the merge request be merged?

- Recommended: yes, and open a follow-up ticket for the slow column sort described under Problems.
- Consequence: the change merges into `next`. The image build and the full browser suite run only after the merge.
- Answer: in a comment on this ticket.
- Proposed rating: 4, because one finding was repaired after the first review. Facts: 6 runs, none failed, 1 return from review, no execution problem. Confirm or correct it in the same answer; optional.

Before you answer, open an exported file in Excel: amounts must appear in one column each. Sign in as north-lead and choose Invoices, Export CSV, or run `npm run export -- --status=open`.

🔗 [north-lead on the invoice list](https://app.example.invalid/ticket/eval-41/test-as/north-lead)

🔗 [Merge request](https://git.example.invalid/team/app/-/merge_requests/41)

Written for Jonas, Developer: cause, code and tests included.

### 🎯 Outcome

EVAL-41 (export invoices as CSV): verdict **OK** at c0ffee2.

### ⚠️ Problems

- Sorting 500 invoices by customer takes 3 seconds: `src/invoices/list.ts:31` loads each customer on its own. This was so before the change and breaks no criterion.
- Not checked: Excel on macOS.

### 📋 Criteria

| Criterion | Result | Observed |
|---|---|---|
| Opens in Excel (AC6) | partial: opening it in Excel, a person's check | valid UTF-8 with byte order mark and semicolons |
| Export button (AC1) | passed | north-lead downloads invoices.csv |
| Visible invoices only (AC2) | passed | filter "open" gives 12 of 40 rows |
| Five-second export (AC3) | passed | 500 invoices in 1.8 seconds |
| Denied for guests (AC4) | passed | no button; direct address returns 403 |
| Column order (AC5) | passed | number, date, customer, total |
| Empty list (AC7) | passed | file with the header row only; working had said failed, its filter was not reset |
| Umlauts intact (AC8) | passed | "Müller" and "Größe" unchanged |
| Export time recorded (AC9) | passed | `exported_at` is set once per export |
| Large accounts (AC10) | passed | 20,000 rows at a steady 40 MB of memory |
| Help text (AC11) | passed | the docs page names button and columns |
| Project checks (AC12) | passed | pipeline green at c0ffee2 |

### 🧪 Manual test report

From working at c0ffee1. Since then only the docs page changed; the empty-list step was repeated at c0ffee2.

| Step | Seen | Result | Criterion |
|---|---|---|---|
| north-lead: open the file in Excel | no Excel available to the agent | not tested: needs a person with Excel | Opens in Excel (AC6) |
| north-lead: open Invoices | "Export CSV" above the list | passed | Export button (AC1) |
| north-lead: choose Export CSV | invoices.csv downloads | passed | Export button (AC1) |
| north-lead: filter "open", export | 12 rows | passed | Visible invoices only (AC2) |
| north-lead: export 500 invoices | done after 1.8 seconds | passed | Five-second export (AC3) |
| north-lead: filter without a match, export | header row only | passed | Empty list (AC7) |
| north-lead: export customer "Müller" | name unchanged | passed | Umlauts intact (AC8) |
| north-lead: open an exported invoice | today's export time | passed | Export time recorded (AC9) |
| north-guest: open Invoices | no button | passed | Denied for guests (AC4) |
| north-guest: open /invoices/export | 403 | passed | Denied for guests (AC4) |

### ✅ Automated tests

- Run at c0ffee2: pipeline `required` green; `npm test -- test/export.test.ts`, 9 passed.
- Not run: image build and full browser suite, which run after the merge.

### Decisions

- The file uses semicolons, because the criteria leave the separator open and Excel expects them here.
