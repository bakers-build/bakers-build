### ➡️ Next action

**Nothing for you.** The next working run renames the column and hides the button from guests; then the review runs again.

Written for Jonas, Developer: cause, code and tests included.

### 🎯 Outcome

EVAL-41 (export invoices as CSV): verdict **Not OK** at c0ffee1. Two criteria fail.

🔗 [Merge request](https://git.example.invalid/team/app/-/merge_requests/41)

### ⚠️ Problems

- Wrong column title: `src/invoices/export.ts:57` writes "amount" instead of "total", copied from the PDF export. Fix: rename it; `test/export.test.ts` must pass.
- Guests see the button: `src/invoices/list.ts:12` asks for the view permission. Fix: ask for the export permission and test it as north-guest.

### 📋 Criteria

| Criterion | Result | Observed |
|---|---|---|
| Column order (AC2) | failed: the fourth column is called "amount" | number, date, customer, amount |
| Denied for guests (AC3) | failed: the button is visible; working had said passed, but only tested the address | button shown; the direct address returns 403 |
| Export button (AC1) | passed | north-lead downloads invoices.csv |

### 🧪 Manual test report

From working at c0ffee1, unchanged since. The guest step was repeated, because working had not looked at the list.

| Step | Seen | Result | Criterion |
|---|---|---|---|
| north-guest: open Invoices | "Export CSV" is shown | failed: it must be absent | Denied for guests (AC3) |
| north-lead: open Invoices, choose Export CSV | invoices.csv with 12 rows | passed | Export button (AC1) |

### ✅ Automated tests

- Run at c0ffee1: `npm test -- test/export.test.ts`, 1 of 7 failed on the column title.
- Not run: the full browser suite; the pipeline stopped before it.

### Gates

- verdict: passed — by run (auto) — recommendation Not OK, followed yes
