# Architecture

bakers.build has three parts with fixed boundaries: a Drupal control plane that owns tickets and runs, a runner that claims work and starts agents, and the skills and `WORKFLOW.md` that tell each agent what to do; this page describes those boundaries and the package layering of the CLI as they are now.

## Control plane

The control plane is a Drupal application. Its code lives in `web/modules/custom/bb_core`, and it is the only authority for a ticket's state.

- **Entities.** Workspaces, teams, projects, tickets, threads, comments, runs, runners, machines, environments, measurements and the terms of the type, recipe and label vocabularies.
- **State machines.** They are defined in code, in `bb_core.workflows.yml`: one ticket workflow, `bb_work`, which every ticket runs, one for threads, one for runs and one for reviews. The kind of work is ticket data: a type, a recipe and labels; a shipment is a ticket of type `ship`, a verification one of type `verification`. A state marked `claimable` may be picked up by a runner. `done` and `cancelled` are never claimable. [Workflows and states](../skills-and-workflows/workflow-reference.md) lists them.
- **Access.** Everything goes through the server's API, JSON:API and the named tools at `/mcp`, authenticated with OAuth. Agents, `bakers ui` and `bakers tools` all write through the server's API; nothing writes behind it.

### Claims

Every claim is made by `RunClaimService`, which rechecks eligibility on the server and mints a run in one atomic step. What a kind of work adds, its candidates and eligibility, sits in its claim rules, a service tagged `bb_core.run_claim_rules`; tickets have `TicketClaimRules`, threads `ThreadClaimRules`. A run belongs to exactly one ticket or one thread and is of that kind, `ticket` or `thread`. A ticket is eligible when:

- the runner is active, its project matches the ticket's, and the ticket's state is claimable, inside the runner's optional list of served states;
- the ticket is assigned to that runner. A ticket with no workflow yet is the exception: any runner of the project may claim it to qualify it;
- it has no open blockers and no active run, and failed runs have neither parked it nor made it wait;
- it is not frozen;
- it already holds a place on the runner's machine, or fewer than `max_parallel` tickets do. A place belongs to the ticket (`place_machine`), not to a run: the first claim takes it, and closing or freezing the ticket gives it back.

A ticket's run is both one attempt at one ticket state and the lease on that ticket. The lease is 300 seconds by default and at most 3,600, and a run that was claimed but never started expires, which makes the ticket claimable again. Run states are `claimed`, `running`, `done`, `expired`, `failed` and `cancelled`.

A run ends on the server. When the ticket moves to its next state, the server closes the run that executed the previous state, and a ticket that enters `done` or `cancelled` closes its last run. No client command releases a run.

A run is cancelled in three ways, each setting the existing state `cancelled`; each also appends its cause to the run's error log:

- *Cancel run* on the ticket page, which logs `cancelled by <account>: Cancel run (ticket <identifier>)`, or in the terminal UI;
- the `bakers_run_cancel` tool (`ticket` or `machine_id`, `reason`), which cancels all of the ticket's `claimed` and `running` runs under the same rule as *Cancel run* (ticket edit access), all or none, and logs `cancelled by <account>: <reason>`; an agent passes its own ticket to stop its run. With `machine_id` it cancels the active runs of every runner on the caller's own machine across projects, skips runs the caller may not cancel, comments once on each affected ticket and returns an empty list when nothing was cancelled, the same for an unknown or foreign machine;
- a change of the ticket's runner, including clearing it: every run still `claimed` or `running` on another runner is cancelled with `runner reassigned`, and the new runner claims the ticket on its next tick. A save that keeps the runner cancels nothing.

Cancelled runs never count toward the failed-run circuit breaker.

### Threads

A thread is an agent conversation in a project, optionally about one of its tickets, on one person's runner. bakers.build stores its title, labels, runner and state, but no messages and no transcript. The one exception is its **context**: up to 8,000 characters that a person or their agent writes for the thread's agent before it starts. Everyone who can read the project can read its threads and their runs.

- **Moves.** A thread is `new`, `waiting`, `running` or `ended`. `ThreadLifecycle` creates, updates, starts, ends, resumes and deletes threads, and only for the runner's owner while they have access to the project; leads and administrators are refused too. The one move out of `ended` is a resume, back to `waiting`; it is refused while the last run is open, when the thread never ran, and once a ticket has its branch. The entity API refuses every write.
- **Context.** Set at creation, changed only while the thread is `new`, and then kept unchanged. The runner puts it last in the agent's first message, after every rule it must not change; a resume sends nothing. Everyone who can read the project can read it.
- **Updates.** The title changes in every state, the ticket only while the thread is `new`; one refused value saves nothing.
- **Worktree.** Asked for at creation and fixed then: the thread gets a `branch_name`, `thread/` and twelve digits of its UUID. Without a branch its agent is started read-only, except in a runtime that isolates.
- **Claims.** A waiting thread goes only to its own runner, before any ticket, and takes no place in `max_parallel`. A runner gets threads only when its claim request says `accepts_threads`, and threads with labels only when it also says `accepts_thread_labels`. One with a worktree ends with a reason unless the request also says `accepts_thread_worktrees`, one with context unless it says `accepts_thread_context`, and a resumed one unless it says `accepts_thread_resume`. A ticket on a thread's branch is not claimed until the thread has ended and its runner has closed the run; `ThreadBranchHold` answers that for the claim and for the stall reason *thread still open*.
- **Labels.** The owner sets them at create or start. The runner follows `agent:` and `runtime:`; one it cannot follow fails the run, which ends the thread, and so does an isolating runtime for a thread with a worktree. A label that now has another name is refused. When a label of a started thread is renamed or deleted before its run is `running`, the thread ends too.
- **Resume.** A resumed thread gets a new run. Its earlier runs tell the runner that it is one: the first run's recorded agent and folder, and the session ID made from its UUID, name the conversation, so nothing else is stored. The runner opens it only when no process of an earlier run is left.
- **Runs.** A run that ends also ends its thread, and ending a thread cancels its open run. Only the runner's owner changes a thread's run, and it cannot move to another thread or runner. Thread runs stay out of run lists, ticket health, Insights and billing.
- **Tools in a thread.** The server cannot tell a thread's agent from its owner, so the runner limits it: the thread tools reach only the thread's own project, create no thread with a worktree or labels, start, resume or give a ticket or context to none that has them, and never end, delete or re-brief the calling thread itself. A thread in a runtime that isolates opens none. A ticket run can only list and read threads.
- **Deletes.** The runner's owner deletes a thread that is `new`, or `ended` with its last run closed, together with its runs; once the runner is gone, the thread's own owner may. Files, branches and the conversation on the runner's machine stay. Deleting the runner or its owner's account ends the thread, which stays listed. Deleting the project deletes its threads; deleting the ticket only detaches them.

## Runner

The runner is the claim-and-dispatch loop that `bakers runner start` runs, in `@bakers-build/conductor`. One runner serves one project checkout, and the control plane coordinates them; there is no central daemon. Each tick does the following.

1. Send a heartbeat, which refreshes the registration and recomputes the machine's load.
2. Read the machine's shared capacity.
3. Finalise runs the server has closed (`done`) or cancelled: stop the agent, store the transcript, compute the effort metrics, close the hosted session. The run keeps its state, and the `run finalised` log names it.
4. Close the terminal and the tool access of threads that ended, remove their sandbox and copy, remove their worktrees or record why one stays, then close their runs. A running thread whose terminal is gone ends the same way. What fails is tried again on the next tick.
5. Reap the worktrees of finished tickets, except one that an open thread works on or, with herdr, has its terminal at.
6. Claim one ticket or thread at a time while the machine has capacity, and dispatch each claim: resolve the agent, ensure the workspace, start the session and mark the run `running`. A failed dispatch marks the run `failed` with the error. A thread needs no capacity and has no hooks. On the host it runs read-only in the project checkout or, with herdr, in the worktree of the ticket it is about; or it runs in its own new worktree, never in the checkout when that worktree cannot be created. When its label names a runtime that isolates, it runs in a throwaway clone of the checkout's current commit.

The runner does not decide implementation, does not write a ticket's state and does not create tickets. The agent does those through the API.

Four typed slots connect the loop to the outside world. The loop depends on the interfaces, never on an implementation, and each slot is filled by an addon. The runner itself runs the lifecycle hooks; [Runner slots](../addons/slots.md) states what the executor and the worktree each own.

| Slot | Interface | What it does | Shipped addon |
|---|---|---|---|
| server | `BbRemote` | Register, heartbeat, claim, read tickets, update runs, finalise | `addon-remote-drupal` |
| executor | `BbExecutor` | Start, stop and clean up a run's terminal; show a fresh worktree | `addon-herdr`, `addon-herdr-core`, `addon-orca` |
| worktree | `BbWorkspace` | Ensure and remove the git worktree of a ticket or a thread | `addon-herdr`, `addon-orca` or `addon-workspace-git` |
| agent | `BbAgent` | Launch command, read the transcript, parse the footprint | `addon-claude`, `addon-codex`, `addon-grok`, `addon-kimi`, `addon-opencode`, `addon-pi` |

The agent for a ticket comes from its `agent:` labels first, then the machine's `default` route, else its first enabled agent. The runner composes three inputs: the machine file, which owns identity, capacity and the agent catalog; the project's `.bakers/project.config.js`, which owns the wiring; and a connection, which is loaded separately and names the server and the sign-in. [Which file owns what](../configuration/index.md) and [project configuration](../configuration/project.md) describe each.

## Skills and `WORKFLOW.md`

The state machine lives in code. Skills and `WORKFLOW.md` hold the instructions for an agent working one state, and the control plane never parses them. A run executes one state: the owning skill does the work, publishes a handoff and a summary, writes the next state, and stops. [The skill contract](skill-contract.md) states the rules.

## CLI package layering

The CLI is one workspace, `bakers-cli/`, of acyclic packages in four layers. A package may depend only on the layers below it.

```mermaid
flowchart TB
  sinks["layer 3: ui, bakers (host)"]
  addons["layer 2: addons/*"]
  lower["layer 1: runner, addon-dropsh"]
  core["layer 0: core"]
  sinks --> addons
  addons --> lower
  lower --> core
```

| Layer | Packages | Rule |
|---|---|---|
| 0, kernel | `@bakers-build/core` | No `@bakers-build/*` dependency at all |
| 1 | `@bakers-build/conductor`, `@bakers-build/addon-dropsh` | Depend on `core` and nothing else |
| 2, addons | every package under `addons/` | Depend on `core`, `conductor` and `addon-dropsh`, plus a short list of named siblings |
| 3, sinks | `@bakers-build/ui`, `@bakers-build/bakers` | May depend on anything; nothing depends on `@bakers-build/bakers` |

What each package owns:

- **`core`** holds the surface-agnostic kernel: configuration loading and path resolution, addon discovery, logging and small utilities.
- **`conductor`** holds the run engine, the `conductor` command and the runner contract, exposed to addons as `@bakers-build/conductor/contract`. The contract lives here, not in `core`, so the kernel stays free of engine types.
- **`addons/*`** hold every mountable capability, one package each. [Addon contracts](../addons/build/addon-api-reference.md) describes them.
- **`ui`** is the `bakers ui` command. It is an application, not an addon, so it may depend on addons.
- **`host`**, published as `@bakers-build/bakers`, is the `bakers` binary. It registers `version`, `config`, `init` and `update` itself, and builds the rest of its command list from the light presets of the command addons. A command's module is imported only when that command runs, so `bakers --help` imports none of them. The environment variable `BAKERS_COMMANDS`, a JSON array of command descriptors, replaces the whole list.

The guard `bakers-cli/scripts/assert-acyclic.mjs` enforces this and fails with the offending edge. It checks that:

- the graph has no cycle, `core` has no `@bakers-ai` dependency, and no package depends on `@bakers-build/bakers`;
- an addon's `@bakers-ai` dependencies stay inside its allowance, and an addon never depends on a sink;
- an addon declares its contract packages as peer dependencies, never as plain dependencies, so the host provides the single shared copy;
- an addon that contributes to the runner surface peers `@bakers-build/conductor`, and one that contributes cockpit tabs peers `@bakers-build/addon-bakers-ui`;
- the layer 1 packages depend on `core` only.

The named sibling edges are `herdr` to `workspace-git`, `essentials` to `name-refs`, and `bakers-ui-artifacts` to `bakers-ui`. Adding another needs an edit to the guard, which is the point: a new edge is a decision.

```sh
cd bakers-cli
node scripts/assert-acyclic.mjs
pnpm exec vitest run host/tests/acyclic.test.ts
```

The first command prints `assert-acyclic: OK` with the package counts; the second is the test that runs it in CI.
