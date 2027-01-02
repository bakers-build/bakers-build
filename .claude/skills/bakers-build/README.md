# bakers.build skills

A project's `WORKFLOW.md` is one entry line plus optional phase-named hints:

```markdown
Invoke `bakers:bb-workflow` and follow it for the ticket's current state.
```

Start from `skills/bb-init-project/references/WORKFLOW.template.md`. No CLI reads or validates these
skills; the agent environment's native skill mechanism loads them.

**Skills are chosen; references are read.** A skill is something a person, the ticket's `recipe`
field, a hint or a subagent start selects. The `recipe` field is written at qualification: the agent
loads every installed `bb-recipe-*` skill completely and picks the method that fits the ask
(`skills/bb-workflow/references/classify.md`). Exactly twenty ship:

| Skill | Job |
|---|---|
| `@bakers-build/bb-workflow` | The frame of every state run: seven phases — `read, provision, work, validate, deliver, outtake, transition` — the state files, routing, binding, replacement and stop rules. |
| `@bakers-build/bb-recipe-matt` | The Matt method for feature, bug and chore tickets. |
| `@bakers-build/bb-recipe-superpowers` | The superpowers method for the same ticket types. |
| `@bakers-build/bb-recipe-ship`, `@bakers-build/bb-recipe-verify` | The recipes of `ship` and `verification` tickets. |
| `@bakers-build/bb-recipe-update` | Applies listed updates with the project's update skill: a `chore` into the base branch, a hotfix (`ship`) into production first, then into development. |
| `@bakers-build/bb-verdict` | The review subagent's start: an independent verdict and findings. |
| `@bakers-build/bb-label-auto` | Loaded by the `bb-workflow` frame for a ticket labelled `auto`, in any state, as every `bb-label-<label>` skill is: it carries the ticket to `done` on its own, asks the user only what is theirs to decide and for one acceptance only when they had something to decide, holds the merge while a check only a person can do is open, and refers technical problems to the developers. |
| `@bakers-build/bb-label-human-review` | Loaded by the frame for a ticket labelled `human-review`, in any state: it passes every gate up to a published review verdict on its own; the assignee or a reviewer (not a service account) confirms the verdict and authorizes the merge. |
| `@bakers-build/bb-label-human-accept` | Loaded by the frame for a ticket labelled `human-accept`, in any state: it passes every gate on its own except the user's acceptance of the result, and the assignee's or a reviewer's verdict on a planned risky change, then merges once no check only a person can do is open. |
| `@bakers-build/bb-label-ticket-question` | Loaded by the frame for a ticket labelled `ticket-question`, in any state: it reaches a human only through the ticket — a question or a technical problem — then freezes it. |
| `@bakers-build/bb-init`, `@bakers-build/bb-init-project`, `@bakers-build/bb-create-project` | Machine, project and workflow setup and upgrades. |
| `@bakers-build/bb-get-started`, alias `@bakers-build/bb-quick-start` | The quick start: one question, an unsandboxed setup of this computer and a project, and a running test ticket. |
| `@bakers-build/bb-create-ticket`, `@bakers-build/bb-scope-change`, `@bakers-build/bb-prepare-time` | Create a ticket, specified with its requester when asked; change its scope; prepare time proposals. |
| `@bakers-build/bb-thread` | Open, rename, end, resume or delete a thread when a person asks; propose one when a conversation turns to a topic of its own. |

**The grid.** A run is state × phase. `qualification`, `plan`, `working` and `review` each have a
state file under `skills/bb-workflow/references/` with exactly seven `## <phase>` sections, which
always run and own gates, publication and transitions. A recipe adds slots
(`## [<type>:]bb-state-<state>` › `### bb-phase-<phase>`; the type slot wins per phase), and
`WORKFLOW.md` and runtime guides add `## bb-phase-<phase>` sections. Every state but `qualification`
runs the recipe's section inside its state file; a state without a state file stops the run. Where a
slot names its own comment, check or merge, it replaces the state file's default.

**References route nothing.** Everything only read — reading a ticket, publishing a comment,
verification, the browser surface, intake, outtake, measurement, merge and the state
write — is a reference under `skills/bb-workflow/references/`, not a skill, and cannot be invoked.
Each has one observable result and never chooses a destination; **a reference owns the command it
performs**. `references/return-to-qualification.md` keeps its guard exception — its only route is the
recovery back to `qualification`. Project parameters are `WORKFLOW.md` hint tables, such as the
origin-label table under `## bb-phase-transition`.

For authoring recipes, guides and hints, read `skills/bb-workflow/references/authoring.md`.

## Setup and upgrades

- `@bakers-build/bb-init-project` initializes, completes, repairs or upgrades a selected machine,
  connection, project or all configuration scopes through initialization, configuration upgrades and
  scoped checks. It preserves partial configurations, optional project connections and existing
  workflow policy, migrates a legacy `WORKFLOW.md` layout, and composes an absent workflow. Package
  update is a separate action. It distinguishes local validity from online authentication readiness
  (workspace optional).
- `@bakers-build/bb-init` (`bakers:bb-init` in Claude Code) guides machine and user setup through the
  documentation. Its wizard explains workspace-manager and development-environment choices,
  checks the selected path, and helps with sign-in. Tool requirements and commands live in the
  documentation; the person installs tools. `@bakers-build/bb-init-project` calls it when a machine
  has no configured user.

Initialization and upgrade are human-initiated capabilities. Neither starts ticket work.

## Shared writes and skill delivery

`@bakers-build/bb-workflow` owns validated writes and uncertain-outcome reconciliation. References
retain returned UUIDs for readback and follow-up work; `@bakers-build/bb-create-ticket` owns the ticket-create
recipe. Normal outgoing validation stays enabled for every write.

This directory is the bundle source. After changing instructions, use the target agent environment's
supported installation/discovery facilities to refresh its bakers.build bundle. Record the source revision,
discovered path and installed manifest version, and inspect the instructions the worker actually
loads, including references and templates. A source edit alone does not update a cached install.
Validate changed skills and run the project's selected real worker example for behavior changes.
Refresh only the selected environment; preserve unrelated global skill libraries.

## Review records and skill size

Every bakers.build `SKILL.md` and every file under `bb-workflow/references/` is limited to 500
whitespace-separated words, including frontmatter, tables and examples.
`node tests/contract/skill-size.mjs` enforces this in the core CI suite;
`node tests/contract/skill-references.mjs` checks links, grid headings and the skill set.

Qualification records intended test users and environments. The shared contract in
`bb-workflow/references/results.md` separates automated checks, agent inspection and human
review, with observed status, identity, environment and evidence. One outtake summary
(`references/outtake.md`) is rendered per state for one reader (`references/reader.md`), *Next action* first; a run that merges adds the done outtake. The newest `acceptance` comment
holds the full criteria list (`references/acceptance.md`).

Provisioning is one `bb-workflow` rule: a check that needs a running environment calls the conductor
tool `provision_up`, whose commands the project configures; no skill names a runtime. The bundle
consumes project-supplied setup, testing and login instructions; domain-specific procedures
belong in the project's documentation, outside this bundle.

Behavioral evaluations use isolated tool-free workers with synthetic tickets. Run
`node tests/skill-eval/run-batch.mjs` from the repository; see `tests/skill-eval/README.md` for
fixtures, prerequisites, artifacts and the distinction from live integration tests.
