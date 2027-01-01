# Write an executor or a workspace

A runner runs each ticket in its own Git worktree, and each run's agent in a terminal. Two addon kinds do that work: the **workspace** owns the worktree, and the **executor** hosts the agent's terminal. This page explains what each one must do and how to write your own. [Runner slots](/addons/slots) lists the shipped ones and how a config picks them.

## What they do

| Slot | Job | Interface |
|---|---|---|
| Workspace | Create or reuse the ticket's worktree; remove it when the ticket is done | `BbWorkspace`: `ensure`, `remove` |
| Executor | Start the agent's terminal in that worktree, stop it, clean it up; optionally show a fresh worktree in the tool | `BbExecutor`: `capabilities`, `startRun`, `stopRun`, `cleanupRun`, optional `openWorkspace`, `beforeWorktreeRemoval`, `closeWorkspace`, `sweepWorkspaces` and `hasTerminal` |
| Runner | Call both, and run every lifecycle hook (`after_create`, `before_run`, `after_run`, `after_done`) itself | — |

The two never call each other. The runner hands the worktree path and the branch from the workspace to the executor, so any executor runs on any workspace's worktree. One runner has exactly one executor and one workspace.

## When the runner calls them

A dispatch:

1. `workspace.ensure(identifier, branch, baseRef)` returns the path and whether it was `created`.
2. Hook `after_create`, on a created worktree or one with no recorded successful `after_create`.
3. `executor.openWorkspace(path, ctx)`, only when the worktree was created.
4. Hook `before_run`.
5. `executor.cleanupRun(branch, runId)`, to clear a leftover of the same run.
6. `executor.startRun(input)`.

The run ends when the server marks it done or cancelled. The runner then calls `stopRun`, stores the transcript, runs `after_run`, and calls `cleanupRun`. For an executor that is not `persistent`, it skips `stopRun` and that `cleanupRun`.

When the ticket is done, the reaper runs `after_done`, then `executor.beforeWorktreeRemoval(worktreePath)`, then `workspace.remove(branch, worktreePath)`. After a `removed` or `already_absent` teardown it calls `executor.closeWorkspace(branch, worktreePath)` for a `persistent` executor. Once per runner process it also calls `executor.sweepWorkspaces()`.

## Write an executor

Import `BbExecutor`, `ExecutorPlugin` and `SpawnRunInput` from `@bakers-build/conductor/contract`. A plugin has `kind: 'executor'`, an `id`, `requiredModules` and an async `createExecutor(config, deps)` factory. Clients read the `id` on runners and runs, so keep it stable. An optional `preflight()` returns `{ ok: true }` or `{ ok: false, cause, fix }`: the runner asks it before each claim and claims nothing while it fails, and `bakers runner check` prints it. The factory returns an executor implementing the methods below.

The [new client tutorial](/addons/build/connect-a-new-client) implements an adapter with two client CLI commands: start and close. For a shipped implementation, inspect `bakers-cli/addons/herdr-core/src/index.ts`. A detached process with empty cleanup methods is not a complete executor: it would leave agents running and cannot recover its terminals after restart.

The rules each method must keep:

- **`startRun(input)`** runs `input.command` in `input.workspacePath` with `input.env` added, and returns once the agent has started. `command` is the agent command the runner built, prompt included. Throw when the launch fails: the run is then marked failed. Keep `env` out of argv and logs, since it carries tokens; the herdr executors write it to a 0600 launch script.
- **`capabilities().persistent`** is `true` when the agent lives on in a hosted terminal after `startRun` returns. It decides only whether the finalising pass calls `stopRun` and `cleanupRun`.
- **`cleanupRun(branch, runId)`** removes **only** that run's terminal. Another run of the same ticket may still be open. It is also called before every `startRun`, so a missing terminal is a quiet no-op. Log failures; never throw.
- **`stopRun(branch)`** signals the agent to stop, before the transcript is read. It must not delete the transcript. Most executors leave it empty and let `cleanupRun` end the terminal.
- **`openWorkspace(path, ctx)`** is optional. Add it when your tool has a window or layout to show for a new worktree. The worktree may come from any workspace, so find it by `path`, not by your own records. Log failures; never throw.
- **`beforeWorktreeRemoval(worktreePath)`** is optional. Add it when your tool shows something in the worktree that must close while the folder still exists. The runner calls it on every removal attempt, but not without a recorded path and never for the main checkout or a folder that contains it. Limit its duration yourself, since the removal waits for it. A throw is logged as a warning and does not hold up the removal.
- **`closeWorkspace(branch, worktreePath?)`** is optional. Add it when your tool keeps a window or workspace per branch that the workspace addon does not remove. Close only what holds nothing but your own terminals; report anything else in the log and return `true`. Return `false` when closing is not safe yet, for example a focused window with nowhere to move focus: the ticket stays on the reap list and the next reap retries. A throw is logged and does not hold up the cleanup.
- **`sweepWorkspaces()`** is optional. It closes windows left over by earlier versions, whose tickets are already cleaned up. The runner runs it on the first reap of each process and again while it returns `false`. [herdr](/addons/herdr) closes a workspace whose checkout under `.bakers-worktrees/` is gone and that holds only the open-layout tab.
- An executor never creates, changes or removes a worktree, and runs no hooks.

Label each terminal with the branch and run id when you start it, so `cleanupRun` can find it again without any state of its own; the runner may have restarted in between. [herdr-core](/addons/herdr-core) does this with `hc` labels.

### Threads

A [thread](/get-started/daily-work/talk-in-a-thread) runs at `workspacePath`: the project checkout, its own worktree, the worktree of the ticket it is about, or, when its label names a runtime that isolates, a copy. It is no ticket run. To host threads, add `createThreadExecutor(config, deps)` to the plugin. It returns a second `BbExecutor`, whose `startRun` gets `SpawnThreadInput`: `thread.uuid` and `thread.title` in place of `ticket`. The runner calls `cleanupRun(thread.uuid, runId)` to end it.

- Start the terminal's name with `Thread` and add the title. Two threads may share a title, so find a terminal by the UUID too.
- **`capabilities().placesThreads`** is optional. With `true` you open the terminal at `input.worktree` (`path`, `branch` and whether it is the thread's `own`): beside the runs of the ticket the thread is about, or at its own worktree. Absent, the place is the main checkout. Start the agent in `workspacePath` all the same; it can be another directory. The runner then keeps a closed ticket's worktree until such a thread ends. Without the capability a thread about a ticket opens in the checkout.
- Close only this thread's terminal; the checkout is the user's own, and the runner removes the thread's worktree itself, through the workspace addon's `remove`.
- Here `cleanupRun` throws when it could not look for the terminal, read the answer or close it. The runner keeps the run open and calls again on its next tick. A terminal that is already gone is still a quiet no-op.
- **`hasTerminal(thread.uuid)`** is optional. It says whether the terminal of a running thread still exists; on the second `false` in a row the runner ends the thread with the reason *its terminal is gone*. Throw when the client cannot be asked or its answer cannot be read: the thread then stays *running*. Without the method a lost terminal goes unnoticed.

Without the method tickets run as before, and a thread ends with the reason that the executor cannot host it.

## Write a workspace

Import `BbWorkspace`, `EnsuredWorkspace` and `WorkspacePlugin` from `@bakers-build/conductor/contract`. A workspace plugin has `kind: 'worktree'`, an `id`, `requiredModules` and an async `createWorkspace(config, deps?)` factory.

Inspect `bakers-cli/addons/workspace-git/src/index.ts` for the shipped Git backend and reusable teardown helper. Its current [branch/base limitation](/addons/workspace-git#good-to-know) is not a model for implementing parent-base selection. `ensure` must validate reuse and branch/base selection; checking only whether a directory exists is insufficient. Never reset an existing branch just to attach a worktree.

The rules:

- **`ensure(identifier, branch?, baseRef?)`** returns the same path for the same ticket on every call, and reuses an existing worktree instead of recreating it. Report `created: true` only when this call made it: the runner runs `after_create` and `openWorkspace` on that. Create a new branch from `baseRef` when it resolves, else from your default base. Return `env` for variables the run needs from your backend.
- **`remove(branch, worktreePath?)`** tears the worktree down. Prefer `worktreePath` over `branch`: the agent may have renamed the branch. Return `removed` after a teardown, `already_absent` when nothing was there, and `unverified` when it may still exist on another host; the reaper retries `unverified` later. Throw only on a real failure.
- `removeGitWorktree` from `@bakers-build/addon-workspace-git` is the Git teardown every shipped workspace falls back to. It refuses to remove the main checkout. Call it after your tool's own teardown, or alone.
- A workspace starts no terminal and runs no hooks.

## Package and select it

The following registration fragment assumes your tested `myExecutor` factory exists. Package it as [Addon contracts](/addons/build/addon-api-reference#write-an-addon) describes, and export the plugin from `src/preset.ts`:

```ts
import type { Preset } from '@bakers-build/conductor/contract';
// Your implementation must satisfy every lifecycle rule above.
import { myExecutor } from './index.js';

export const executors: Preset['executors'] = (acc, opts) => [
  ...acc,
  myExecutor(opts as Parameters<typeof myExecutor>[0]),
];
export const scopes: Preset['scopes'] = ['machine', 'project'];
```

A workspace exports `worktrees` the same way. Declare `['project']` when the addon also has hook listeners.

Then select it in `.bakers/project.config.js`, either by listing the addon or by naming the slot:

```js
addons: ['my-executor-addon'],
// or, explicitly, with options:
executor: { use: 'my-executor-addon', with: { command: 'codex' } },
worktree: { use: '@bakers-build/addon-workspace-git' },
```

A machine may override the executor in `~/.bakers/machine.config.js`; the workspace always stays with the project. `bakers config check` shows which file the executor came from.

## Test it

Test the executor through `startRun` and `cleanupRun` with your tool's CLI replaced by a recording function, as `bakers-cli/addons/herdr-core/tests/executor.test.ts` does. Test a Git workspace against a real temporary repository, as `bakers-cli/addons/workspace-git/tests/` does. The runner's own suites use `@bakers-build/addon-fake` as both slots.

## Migrating an addon

`BbExecutor.runHook`, `BbExecutor.removeWorktree` and `BbWorkspace.applyOpenLayout` are retired. The runner runs project hooks; move removal to `BbWorkspace.remove` and the open layout to `BbExecutor.openWorkspace`. herdr rejects `with.hooks`; move those commands to top-level `hooks`.
