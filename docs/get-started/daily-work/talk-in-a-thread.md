# Talk to an agent in a thread

**Ask an agent about the project, or [about a ticket](/get-started/daily-work/talk-about-a-ticket).** A thread runs on your own runner and reads the project checkout. To let it change something, [give it a worktree](/get-started/daily-work/give-a-thread-a-worktree) or [a throwaway sandbox](#choose-the-agent-and-the-runtime).

**You need:** a running runner of your own with [herdr](/addons/herdr#threads), [herdr-core](/addons/herdr-core#threads), [Orca](/addons/orca#threads) or [Rex](/addons/rex#threads), and a default agent that can [hold a conversation](/addons/agents#good-to-know).

1. **Start it.** Press `n` on the project's [**Threads** tab](/addons/bakers-ui/usage#threads) in `bakers ui`, enter a title and press `Enter`, or ask your agent:

   ```text
   Create a thread "Why is the build slow?" on my runner and start it.
   ```

   The agent calls `bakers_thread_create` and `bakers_thread_start` ([tools](/cli/tools)).

2. **Open its terminal.** The name starts with `Thread` and carries the title. The executor pages above say how to open it, also over SSH.

3. **End it.** Press `x` on it in `bakers ui`, ask your agent, or close its terminal.

**Done when:** the thread is *ended*. An ended thread cannot start again. If the runner ended it, its detail and `bakers_thread_read` show the reason.

## Choose the agent and the runtime

Select them under **Labels** in the **New thread** form of `bakers ui`, or name them as labels when you ask your agent to create or start the thread:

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

Labels are fixed once the thread starts. An unknown alias [ends it](/configuration/slot-catalogs#which-entry-runs-a-thread), and so does renaming or deleting one of its labels before the agent opens, also when a workspace transfer gives the label another name. If a labelled thread stays *waiting*, update the runner.

With a runtime that isolates, the agent works in a copy of the current commit, without your uncommitted files. **Everything changed there is lost when the thread ends** ([what the sandbox holds](/configuration/slot-catalogs#a-thread-s-sandbox)).

## Good to know

- On the host, without a worktree, the agent [starts read-only](/addons/agents/read-only-threads), also with `yolo`. It proposes a ticket instead.
- A thread needs no free place and runs on the host unless a label says otherwise, also where tickets run isolated. There a `yolo` agent runs in `system` mode: your own harness settings decide what it asks. [`runtime.allow_unsandboxed`](/configuration/machine) keeps `yolo`; so does a runtime that isolates.
- It has the bakers.build tools and writes only in the thread's project. Addon tools such as `ddev` need a ticket.
- No hook or workflow step runs, and no transcript is stored.
- End your threads before changing the runner's executor or herdr session, which ends them.
- The agent survives a restart of the runner, not of the machine; the thread [may stay *running*](/addons/bakers-ui/usage#threads).
