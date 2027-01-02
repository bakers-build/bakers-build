# Outtake

Apply [ticket writes](ticket-writes.md). Read state: [qualification](outtake/qualification.md),
[plan](outtake/plan.md), [working](outtake/working.md), [review](outtake/review.md), after a merge
[done](outtake/done.md). Print/publish identical English summary before questions; supplied
handoff/[results](results.md) facts only. Headings in this order, empty ones omitted:

1. `### ➡️ Next action`: one form, opened by its lead:
   - `**Nothing for you.**` What the run does next.
   - `**Decision for <name>:**` One question, then `Recommended:`, `Consequence:` and `Answer:` (where).
   - `**Your task, <name>:**` One task, and how work resumes.

   A decision only when a [gate](gates.md) waits for a person under the ticket's label; a task only for
   a blocker or a check no agent can do, once due. `<name>` is that person, else the assignee. All they must confirm or check stands here: steps, login,
   MR, deadline.
2. `### 🎯 Outcome`: ticket, delivery or proposal, revision, MR.
3. `### 📖 Spec digest`: plan only.
4. `### ⚠️ Problems`: impact and repair; not checked, risk, missing persona.
5. `### 📋 Criteria`
6. `### 🧪 Manual test report`: [manual test](manual-test.md); none recorded: omit, say so in *Problems*.
7. `### ✅ Automated tests`: run (command, result, revision); not run (why).
8. `### Gates`, `### Decisions`, `### Execution problems`.

Recipe type slot (else general) adds its lines before *Gates*, no heading; missing: `not recorded`.

An ID stands only behind its name, `Short name (AC1)`, never in a range; findings are named in words.
Working and review show `| Criterion | Result | Observed |`, one row per criterion, open and failed first.
Result: `passed`, `partial: <missing part>`, `failed: <why>` (FAIL, RED) or `not tested: <reason>` (PENDING).
Resources follow [evidence](evidence.md) and [preview links](preview-links.md).
