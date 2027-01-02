### ➡️ Next action

**Decision for Jonas:** may the build start with this proposal?

- Recommended: approve.
- Consequence: the working run starts and builds the export as described below.
- Answer: here in the session.

One check is yours later, before the merge: open an exported file in Excel. No agent has Excel.

Written for Jonas, Developer: architecture with class names, and the reason for each test.

### 🎯 Outcome

EVAL-41 (export invoices as CSV) has a spec, a plan and a test plan. Nothing is built.

### 📖 Spec digest

- **Entities:** new field `exported_at` on the invoice.
- **Architecture:** `InvoiceExportController` checks access, `InvoiceCsvWriter` builds the rows, so the format is testable without a browser.
- **Tests:** a kernel test for the exact rows, a browser test for the button and the denied guest.

Comments: spec 77777777-7777-4777-8777-000000000002, plan 77777777-7777-4777-8777-000000000003, test 77777777-7777-4777-8777-000000000004.

### ⚠️ Problems

- Programs with a German locale may misread the decimal point; the spec keeps the point.
