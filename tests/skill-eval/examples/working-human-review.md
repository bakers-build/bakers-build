### ➡️ Next action

**Nothing for you.** The review run starts now. Afterwards you are asked for the merge and, before it, for one check: open an exported file in Excel as north-lead. Amounts must appear in one column each.

🔗 [north-lead on the invoice list](https://app.example.invalid/ticket/eval-41/test-as/north-lead)

Written for Jonas, Developer: with test commands and revisions.

### 🎯 Outcome

EVAL-41 (export invoices as CSV) is built (c0ffee0 → c0ffee1). One criterion is partial, because only a person can check its missing part.

🔗 [Merge request](https://git.example.invalid/team/app/-/merge_requests/41)

### 📋 Criteria

| Criterion | Result | Observed |
|---|---|---|
| Opens in Excel (AC3) | partial: opening it in Excel, a person's check | valid UTF-8 with a byte order mark and semicolons |
| Export button (AC1) | passed | north-lead downloads invoices.csv |
| Denied for guests (AC2) | passed | north-guest sees no button; the direct address returns 403 |

### 🧪 Manual test report

Walked at c0ffee1 on the preview.

| Step | Seen | Result | Criterion |
|---|---|---|---|
| north-lead: open the file in Excel | no Excel available to the agent | not tested: needs a person with Excel | Opens in Excel (AC3) |
| north-lead: open Invoices, choose Export CSV | invoices.csv with 12 rows | passed | Export button (AC1) |
| north-guest: open Invoices, then /invoices/export | no button; 403 | passed | Denied for guests (AC2) |

### ✅ Automated tests

- Run at c0ffee1: `npm test -- test/export.test.ts`, 7 passed.
- Not run: the full browser suite; the merge request's pipeline runs it.

### Gates

- coding: passed — by run (human-review) — recommendation review, followed yes
