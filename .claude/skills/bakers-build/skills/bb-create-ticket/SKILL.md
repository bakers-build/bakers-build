---
name: bb-create-ticket
description: Use when an idea or intake should become a bakers.build ticket, specified with its requester when asked, or to resume a creation.
---

# Create a ticket

Before any ticket write, apply [ticket writes](../bb-workflow/references/ticket-writes.md).

Your user's profile says whether to specify and which questions you answer; ask the requester only
the rest. The host may add a conversation link, a conductor and the wish to specify.

1. **Create** after the [prior-art search](../bb-workflow/references/prior-art-search.md); a hit
   stops for a decision. Use the verbatim title, the Markdown description and the intake's recipe,
   type and parent; a requested priority goes in the `priority` field (1 High, 2 Medium, 3 Low)
   and the source issue URL the intake names in `origin`; read it back; add the conversation link.
   An existing ticket is read, never replaced. From an origin issue, carry each condition, scope limit or
   exception in its title, description or comments into the description.

   **Deployment or hotfix** (type `ship`): before the create, read `environments` and the
   repository's `default_branch` with `bakers_project_read`. In one question ask the requester,
   whatever the profile says, for the base branch and the environment, each only when the request
   does not name it. Suggest production and its `branch` for a hotfix; for a release, production
   and the default branch as its source. An environment the project lacks: create nothing and name
   it; a person adds it to the project first. Pass `base_branch` to the create; the next write adds
   the environment with `bakers_ticket_update` `environments_add`, and its result must show both.
   For other tickets ask neither.
2. **Specify** it based on your user, when the profile or the request says so, as
   [specify](../bb-workflow/references/specify.md) does.
3. **Otherwise qualify** it based on the intake, its confirmation the approval: publish the
   `qualification` as [qualification › outtake](../bb-workflow/references/qualification.md#outtake)
   lists, then the `summary`, and move to `plan`; read it back. A confirmed intake with `spec`,
   `plan` and `test` publishes them too and moves to `working`. Last, set the intake's conductor
   ([people](../bb-workflow/references/people.md)).
   In a checkout, apply [agent choice](../bb-workflow/references/agent-choice.md) and
   [origin status](../bb-workflow/references/origin-status.md). Reply with the identifier and its
   state.
