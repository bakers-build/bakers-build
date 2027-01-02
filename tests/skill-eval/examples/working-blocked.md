### ➡️ Next action

**Your task, Jonas:** create the test account north-guest on the preview, or ask its operator to. Then comment "north-guest exists" on this ticket; the next working run continues with the denied-access check.

Written for Jonas, Developer: with test commands and revisions.

### 🎯 Outcome

EVAL-41 (export invoices as CSV) is built (c0ffee0 → c0ffee1) but stays in working: access for guests could not be checked.

🔗 [Merge request](https://git.example.invalid/team/app/-/merge_requests/41)

### ⚠️ Problems

- The test account north-guest is missing. No other account replaces it, so nobody has seen what a guest gets.

### 📋 Criteria

| Criterion | Result | Observed |
|---|---|---|
| Denied for guests (AC2) | not tested: the account north-guest is missing | nothing |
| Export button (AC1) | passed | north-lead downloads invoices.csv with 12 rows |

### 🧪 Manual test report

Walked at c0ffee1 on the preview.

| Step | Seen | Result | Criterion |
|---|---|---|---|
| north-guest: open Invoices | nothing | not tested: the account is missing | Denied for guests (AC2) |
| north-lead: open Invoices, choose Export CSV | invoices.csv with 12 rows | passed | Export button (AC1) |

### ✅ Automated tests

- Run at c0ffee1: `npm test -- test/export.test.ts`, 7 passed.
- Not run: `npm test -- test/export-access.test.ts`, it signs in as north-guest.

### Execution problems

- The browser download was blocked by the network, twice: about 10 minutes lost. Improvement: add the browser to the image of the isolation.
