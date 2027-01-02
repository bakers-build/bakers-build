# Skill contract

A ticket state is run by one frame skill, `bb-workflow`, which routes the state to its state file and binds the recipe, the runtime guide and the project's hints; this page states how those pieces fit together.

bakers.build ships no workflow engine and no loader. It ships skills, which are Markdown instructions an agent reads, and the agent's native skill mechanism loads them. No CLI command reads or validates them. For the practical path, see [How it works](../skills-and-workflows/workflow-reference.md#how-a-run-works) and [Configure your workflow](../skills-and-workflows/workflow-file.md). The authoring reference is `.claude/skills/bakers-build/skills/bb-workflow/references/authoring.md`.

## Skills and references

A skill is something that is *chosen*: by a person, by the ticket's `recipe` field, by a provision hint, as a subagent's start, or by the agent from its description. bakers.build ships twenty:

| Skill | Chosen by |
|---|---|
| `bb-workflow` | the `WORKFLOW.md` entry line; the frame of every state run |
| `bb-recipe-matt` | the ticket's `recipe` field; the Matt method for `feature`, `bug` and `chore` tickets |
| `bb-recipe-superpowers` | the ticket's `recipe` field; the superpowers method for the same types |
| `bb-recipe-ship` | the ticket's `recipe` field; for `ship` tickets |
| `bb-recipe-update` | the ticket's `recipe` field; for `chore` updates and `ship` hotfixes |
| `bb-recipe-verify` | the ticket's `recipe` field; for `verification` tickets |
| `bb-verdict` | the review state, as its subagent's start |
| `bb-label-auto` | the `bb-workflow` frame, for a ticket labelled `auto`, in any state |
| `bb-label-human-review` | the `bb-workflow` frame, for a ticket labelled `human-review`, in any state |
| `bb-label-human-accept` | the `bb-workflow` frame, for a ticket labelled `human-accept`, in any state |
| `bb-label-ticket-question` | the `bb-workflow` frame, for a ticket labelled `ticket-question`, in any state |
| `bb-init`, `bb-init-project`, `bb-create-project` | a person, for setup |
| `bb-get-started`, its alias `bb-quick-start` | a person, for the quick start |
| `bb-create-ticket`, `bb-scope-change`, `bb-prepare-time` | a person or a host, for a ticket or time proposals |
| `bb-thread` | a person, for a thread; or the agent itself, to propose one when a conversation turns to a topic of its own |

Everything that is only *read* is a reference of `bb-workflow`, under `bb-workflow/references/`: the four state files, read-ticket (including the run frame), ticket-writes (including comment publication), provisioning, verification, the browser surface, outtake, measurements, merge and the state write. A reference is not a skill and cannot be invoked.

## The grid

A run is **state × phase**. Every state run passes seven phases in order: `read, provision, work, validate, deliver, outtake, transition`. Each state with a state file — `qualification`, `plan`, `working`, `review` — has exactly one `## <phase>` section per phase, and that section always runs: it owns gates, publication and transitions. Guidance adds a **slot** to a cell under a prefixed heading; a heading under another name is never read.

**Two-file rule:** what state X does for type Y reads from X's state file plus the recipe's slots for X.

## The frame

`bb-workflow` is the single entry point. A project's `WORKFLOW.md` starts with one line that invokes it. It reads the ticket through `references/read-ticket.md` and routes by state. The routing table has two rows:

| State | Flow |
|---|---|
| `qualification` | `references/qualification.md` |
| every other state | the recipe's `bb-state-<state>` section, run inside the state file of that name (`plan`, `working`, `review`) |

It then resolves the recipe, renders the intake (`references/read-ticket.md`) once and starts the state file's `## read`. A state without a state file stops the run and names the state.

Every ticket runs the one workflow `bb_work`: `qualification → plan → working → review → done`. A shipment and a verification are tickets of type `ship` and `verification` whose recipes, `bb-recipe-ship` and `bb-recipe-verify`, say what `plan`, `working` and `review` mean for them. A hotfix is a `ship` ticket with the recipe `bb-recipe-update`.

`plan` and `working` check the latest qualification inline and continue on `qualified`; an invalid handoff loads `references/return-to-qualification.md`. Provisioning is lazy: the runtime is brought up before the first action that needs it, and skipped when nothing does.

## Recipes

A recipe is one skill named `bb-recipe-<method>` per engineering method, free of domain and runtime. Its description names the method and the ticket types it covers and carries no selection rule; qualification loads every installed recipe completely and chooses by fit, optionally guided by `WORKFLOW.md`. Its sections are `## bb-gates` (one row per declared type: `default`, added gates, or the own type's gates; a missing row for an own type stops the run, see the frame's `references/gates.md`), `## bb-state-<state>` and, where a type differs, `## <type>:bb-state-<state>`; each holds `### bb-phase-<phase>` slots only where the method adds something. Per phase the type slot wins, then the general one, else none. A slot supplies method; where it names its own deliverable, comment, merge or check, that replaces the state file's default. Approval, the coding gate, the verdict and every readback stay, and a transition slot only picks among the gate's destinations. A recipe names the method's original skills, links no `bb-workflow` reference, calls no other bakers.build skill, and leaves domain, runtime and project commands to guides and hints. A recipe may live in any plugin. The shipped recipes are `bb-recipe-matt`, `bb-recipe-superpowers`, `bb-recipe-ship`, `bb-recipe-update` and `bb-recipe-verify`.

The ticket's `recipe` field names the recipe, without the `bb-recipe-` prefix; it is empty until qualification chooses, and an empty field after qualification sends the ticket back there. Its `ticket_type` field selects the type slots.

## Runtime guides

A runtime guide is one skill named `bb-runtime-<tech>` that says how to provision, execute, lint, test and hand over persona logins in one technology, under `## bb-phase-<phase>` sections. A project names its guide in its `## bb-phase-provision` hint. None ships: a run brings its environment up through the runner tool `provision_up` (`bb-workflow` › *Rules* › *Provision*), whose commands the project configures, so no skill names a runtime.

## Project hints

`WORKFLOW.md` is the entry line plus optional `## bb-phase-<phase>` sections and nothing else. `## bb-phase-work` holds a `| When | Skill |` table and `## bb-phase-validate` a `| When | Command |` table; a run applies every matching row. `## bb-phase-outtake` names the test-user list and how personas get logins. `## bb-phase-transition` holds the origin-label table (`| State | Origin label |`), the only source `references/origin-status.md` reads; without the table no origin label is ever written, and a table label is written only in the spelling of an existing project or group label, matched ignoring case. Repository conventions and test lore belong in repository docs that `CLAUDE.md` points to.

## Binding and stop rules

Recipe sections and hint rows are binding: the agent loads every skill they require, reading its complete `SKILL.md`, before the work it governs, and announces what it loaded. A hint may mark a skill advisory. A required skill is replaced only when the user explicitly asks, and the outtake names the replacement.

If the recipe, its state section, the ticket's type among the recipe's declared types or a required skill cannot be resolved, the run stops and reports the exact identifier, before it edits a file, commits, publishes a comment, asks for confirmation or transitions the ticket.

## References route nothing

A reference produces one outcome and chooses no destination. Two exceptions exist: `references/return-to-qualification.md` may send a ticket back to `qualification`, and the `bb-create-ticket` skill owns the first routing of a new ticket. The global rules every run keeps live in `bb-workflow` and its references.

## Handoff and transition order

Every state finishes in the same order. At `outtake` it publishes the typed handoff and one `summary` rendered through `references/outtake.md`, prints it, completes any confirmation the state requires and records optional measurements. At `transition` it publishes the status to the origin issue when authorized, then writes the ticket's next state and reads it back. After the state write the run stops, because the runner ends the run shortly after it. Handoffs and ticket text are Markdown in the `bb_rich` format, which strips raw HTML.

## Handoffs and review

Qualification records `test_as`: the test personas who check the change and what each should see.
The `bb-workflow` *Provision* rule keeps every persona, and the method the `WORKFLOW.md` `bb-phase-outtake` hint names issues its login link; a missing persona stays **missing**.

`bb-workflow/references/results.md` separates automated tests, agent inspection and human review.
Results retain persona, environment, observation, revision and evidence. Authored tests are not
executed tests. Agent inspection is not human acceptance. `PARTIAL` marks a criterion whose named missing part only a person can check; it may pass the coding gate and the verdict, and becomes that person's task; the merge waits for their answer under every label. Every other gap fails.

Each state renders the outtake once; the run that merges adds the done outtake. Typed comments retain full
records. The summary, questions and testing instructions fit one reader by their profile and say so in one line (`references/reader.md`). Only working writes the `testing_instruction`; every review reply ends with the newest one verbatim, or says none exists, and a wrong step becomes a finding in `review`. Every run notes the execution problems that hindered it, such as a missing tool or a long wait, and its summary lists them last under *Execution problems*. The run that closes a feature, bug or chore ticket as done proposes a rating from these notes and the run list, shows it beside the existing question, and publishes one `retro`, also without an answer; only a person's explicit answer writes `job_rating.score`. The summary opens with *Next action* in one of three forms: nothing for you, one decision or one task. Qualification, working and review name every criterion in words; done links the review. Working and review add a criteria table and the agent's own manual test report.

The newest `acceptance` comment holds the complete criteria list with IDs and short names. Qualification publishes it and every later state reads that one; only older tickets, and a list the server refused for its size, keep the criteria in `qualification`. A changed criterion gets a new ID, and the full list is published again.

## Size and verification

Every bakers.build `SKILL.md` and every file under `bb-workflow/references/` permits 500 whitespace-separated words, including frontmatter and code.
`node tests/contract/skill-size.mjs` enforces this in CI, plus always-read byte limits of
19.8/12.1/20.1/16.4 KB for qualification/plan/working/review. Ordered manifests interleave `always:`
lines with conditional reads at their consuming steps; the guard sums every always-read file once. The guard also counts `reader.md` for every state: *Routing* in `bb-workflow/SKILL.md` loads it, so no state file lists it. Remove repetition instead of moving entire instructions elsewhere.

`node tests/contract/skill-references.mjs` is the one structure check: links resolve, retired skill names are absent, grid headings are valid, every state file has the seven phases, `reader.md` is linked before the labels in `bb-workflow/SKILL.md` and named in no other skill file than `outtake.md`, `WORKFLOW.md` holds only `## bb-phase-*` sections, recipes link no frame reference and call no other bakers.build skill, no skill declares an input, exactly the bundle's skills exist, no contributor-facing file requires a private keytec skill, and every project skill `WORKFLOW.md` names exists under `.claude/skills/`. No skill check asserts a sentence.

Use these guides to run or extend evaluations. They use synthetic facts, without live integration.

- [Test a skill](test-skills.md) — Generate an isolated example and replay its checks offline.
- [Add a skill test](add-skill-test.md) — Extend fixtures, validation profiles and CI coverage.
- [Test the coding outtake](test-run-outtake.md) — Check presentation, review resources and exact login URLs.
