# Accept results

Check an agent's delivered change and tell the team whether it is ready or needs more work.

The path is: **open the result → try it → write your findings → agree the next step**.

Two people may be involved:

- The **reviewer** tries the result and writes a review.
- The **assignee**, the person the ticket is assigned to, publishes that review for the ticket's readers.

**You need:** ticket access, acceptance criteria and the latest summary. To try an application, you also need a running preview and any required login.

## Review the result

These steps are for the human reviewer.

1. **Get assigned.** Ask someone who can edit the ticket to add you under **Properties → Reviewers**. You can then choose **Write a review** in **Reviews**. Skip this step if you are already listed. Assignment grants no workspace access or ticket-edit permission.

   **Tickets → Review requests** (`/<workspace>/tickets/review-requests`, a second tab beside **My work**) lists every open ticket that names you as a reviewer. A ticket is ready for you when it carries the `ready-to-test` label: narrow the list with the **Label** facet. Every ticket list also has a **Reviewer** facet, and agents find your reviews with the `reviewer` filter of [`bakers_ticket_search`](/cli/ticket-search).

   `ready-to-test` is a status label, set and cleared by bakers.build; no skill reads it. The ticket gets it when the working run publishes the testing instruction and loses it on any state change except into review. You may also set or remove it by hand. If you ticked **Review requested** in your [mail settings](/configuration/guides/get-emails-about-ticket-activity), you get one mail when the ticket gets the label, not when you are added.

2. **Open the result.** At the top of the ticket's Overview, the **Your review** panel, shown only to listed reviewers, names what is due, the newest merge request and a link to the Testing tab. Open the ticket's **Testing** tab (`/<workspace>/ticket/<id>/testing`, between Overview and Comments; in `bakers ui` between Overview and Runs). It shows the newest testing instruction, which only the working run writes; the review run prints the same text unchanged at the end of its reply and reports a wrong step as a finding. It holds what changed, the steps, a login link per test account and the preview link. "Nothing to test yet." means no working run has written one. Read the latest `summary` comment for the merge-request link; note the version being checked. Ask for any missing link, login or test instructions.

   With Ports, **Share services** in the **Test services** panel on the Testing tab requests preview links. The operator must first start the service and configure the tunnel; [Ports](/addons/ports) explains setup. Reviewer assignment starts neither. A tunnel link may be public; the application can still require a login.

3. **Try the task.** Start with the summary's **Next action**: it names what only you can check and by when. The **Manual test report** shows what the agent saw at each step; the Testing tab holds the same steps for you. Compare the result with each acceptance criterion, including requested error and access checks. For documentation, read the pages and follow their links. Check the recorded test results too; name anything you could not verify.

4. **Write your findings.** Choose **Reviews → Write a review**. Include what you checked and what needs attention. For example:

   > Checked preview abc123 on desktop and mobile. Creating a ticket works on desktop. On mobile, Save is hidden, so criterion 2 fails. Please fix this before delivery.

5. **Submit the review.** **Save draft** keeps your text private and editable. **Submit review** sends it to the assignee and locks the text. Your checking step is complete when the review shows **Submitted**.

::: warning A review is not a verdict or a merge permission
A submitted review publishes your findings once the assignee chooses Accept; it confirms no verdict and authorizes no merge. Under `human-review` or `human-accept`, confirm the agent's verdict and authorize the merge in a ticket comment newer than the verdict. The panel and the review dialog say the same.
:::

## Publish the review comment

This step is for the **assignee**. Open the submitted review in **Reviews** and choose:

- **Accept** to publish the review comment for the ticket's readers.
- **Reject** to leave it unpublished.

::: tip What does Accept mean here?
It means **publish this review**, including any problems it reports. The button does not approve the implementation, finish the ticket or merge code.
:::

## Decide what happens next

Use the findings to tell the agent what should happen next:

- **Something fails:** describe the problem and the affected criterion; request a correction.
- **Something was not checked:** request the missing check before deciding.
- **The requirement needs changing:** agree the new scope first; ask your agent to use `bb-scope-change`.
- **The result meets the criteria:** say so explicitly. Give merge or deployment permission only when you intend that next action.

For example: “The result meets the criteria. Wait for my merge instruction.” A merge needs explicit permission for the specific merge request, passing required CI checks and a mergeable branch. Deployment follows your project's workflow.

**Done when:** the findings and next action are recorded, with someone responsible for that action. This completes your review; the ticket follows its own workflow to completion.

## Confirm or correct the proposed rating

Beside the merge question the agent shows a proposed rating from 1 to 5, for example "Proposed rating: 3, because the column order needed a second run. Facts: 6 runs, none failed." Answering it is optional and delays nothing:

- **Confirm:** write "rating as proposed", or the number, in the same answer.
- **Correct:** write your number, and why if you like. For example: "Merge it. Rating 4, that was a small thing."
- **Leave it:** "Merge" or "yes" alone approves only the merge. The rating stays "Not confirmed" and appears in no statistic.

When the ticket closes as done, the run publishes a **retro** comment: the rating with its facts, what went well, the problems of all runs and the most useful improvements. A corrected rating keeps both numbers. Improvements are only offered; ask for a follow-up ticket if you want one. [Ticket metrics](/skills-and-workflows/ticket-metrics) describes the stored rating.

## Agent review and human review

You performed a **human result review**. The workflow's `review` state is an **agent code review**: an agent checks the changes against requirements and repository standards.

The recipe decides whether agent review is required; Matt requires it for features. It does not automatically assign a human reviewer. Publishing your review changes neither the workflow state nor its required agent checks.

**Next:** [Follow the ticket](/get-started/daily-work/follow-a-ticket) through corrections or authorized delivery.
