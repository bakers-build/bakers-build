# Talk to an agent in a thread

**Ask an agent about the project, or [about a ticket](/get-started/daily-work/talk-about-a-ticket).** A thread runs on your own runner and reads the project checkout. To let it change something, [give it a worktree](/get-started/daily-work/give-a-thread-a-worktree) or [a throwaway sandbox](#choose-the-agent-and-the-runtime).

**You need:** your own running runner with [herdr](/addons/herdr#threads), [herdr-core](/addons/herdr-core#threads), [Orca](/addons/orca#threads) or [Rex](/addons/rex#threads), and a default agent that can [hold a conversation](/addons/agents#good-to-know).

1. **Start it.** Press `n` on the project's [**Threads** tab](/addons/bakers-ui/usage#threads) in `bakers ui`, or ask your agent:

   ```text
   Create a thread "Why is the build slow?" on my runner and start it.
   ```

   The agent calls `bakers_thread_create` and `bakers_thread_start` ([tools](/cli/tools)). Give it [what you settled so far](/get-started/daily-work/start-a-thread-with-context).

2. **Open its terminal.** Its name is `Thread` plus the title; in herdr [its place varies](/addons/bakers-ui/usage#where-herdr-opens-a-thread). The executor pages explain how.

3. **End it.** Press `x` on it in `bakers ui`, ask your agent, or close its terminal.

**Done when:** the thread is *ended*. If the runner ended it, its detail and `bakers_thread_read` show the reason. You can [resume](/get-started/daily-work/resume-a-thread) or [delete it](/get-started/daily-work/start-a-thread-with-context#rename-or-delete-it).

## Choose the agent and the runtime

Select them under **Labels** in `bakers ui`, or name them when creating or starting threads:

```text
Start a thread "Try the new parser" on my runner with the labels agent:opus-high and runtime:box.
```

- `agent:<alias>`: an agent of your machine with the model, effort and permissions of its entry.
- `runtime:<alias>`: a runtime of your machine; without it, the host.

```js
// ~/.bakers/machine.config.js
addons: ['@bakers-build/addon-claude'],
agents: {
  catalog: [
    { harness: '@bakers-build/addon-claude', alias: 'sonnet', with: { model: 'sonnet' } },
    { harness: '@bakers-build/addon-claude', alias: 'opus-high', with: { model: 'opus', effort: 'high', permissions: 'yolo' } },
  ],
},
runtime: {
  catalog: [{ alias: 'box', use: '@bakers-build/addon-runtime-docker' }],
},
```

Labels are fixed at the start. An unknown alias [ends it](/configuration/slot-catalogs#which-entry-runs-a-thread), and so does renaming or deleting one of its labels before the agent opens, also when a workspace transfer renames it. If a labelled thread stays *waiting*, update the runner.

With a runtime that isolates, the agent works in a copy of the current commit, without your uncommitted files. **Everything changed there is lost when the thread ends** ([what the sandbox holds](/configuration/slot-catalogs#a-thread-s-sandbox)).

## Good to know

- On the host, without a worktree, the agent [starts read-only](/addons/agents/read-only-threads), also with `yolo`. It proposes a ticket instead.
- A thread needs no free place and runs on the host unless a label says otherwise, also where tickets run isolated; there a `yolo` agent runs in `system` mode: your own harness settings decide what it asks. [`runtime.allow_unsandboxed`](/configuration/machine) keeps `yolo`; so does a runtime that isolates.
- It has the bakers.build tools and writes in the thread's project; elsewhere it only [creates tickets](/addons/build/tools). Addon tools such as `ddev` need a ticket.
- No hooks run, no transcript is stored.
- End your threads before changing the runner's executor or herdr session, which ends them.
- The agent survives a runner restart, not a machine restart; the thread [may stay *running*](/addons/bakers-ui/usage#threads).
