# Talk to an agent in a thread

**Ask an agent about the project without creating a ticket.** A thread runs on your own runner, in the project checkout or in a throwaway sandbox.

**You need:** a running runner of your own with [herdr](/addons/herdr#threads), [herdr-core](/addons/herdr-core#threads), [Orca](/addons/orca#threads) or [Rex](/addons/rex#threads), and a default agent that can [hold a conversation](/addons/agents#good-to-know).

1. **Start it.** Press `n` on the project's [**Threads** tab](/addons/bakers-ui/usage#threads) in `bakers ui`, or ask your agent:

   ```text
   Create a thread "Why is the build slow?" on my runner and start it.
   ```

   The agent calls `bakers_thread_create` and `bakers_thread_start` ([tools](/cli/tools)).

2. **Open its terminal.** The name starts with `Thread` and carries the title. The executor pages above say how to open it, also over SSH.

3. **End it.** Press `x` on it in `bakers ui`, ask your agent, or close its terminal.

**Done when:** the thread is *ended*. An ended thread cannot start again. If the runner ended it, its detail and `bakers_thread_read` show the reason.

## Choose the agent and the runtime

Name them as labels when you create or start the thread:

```text
Start a thread "Try the new parser" on my runner with the labels agent:opus-high and runtime:box.
```

- `agent:<alias>`: an agent of your machine with the model, effort and permissions of its entry. Add an entry for each combination you use.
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

- A thread needs no free place on the machine and runs on the host unless a label says otherwise, also where tickets run isolated. On such a host a `yolo` agent runs in `system` mode, so your own settings of the harness decide what it asks. [`runtime.allow_unsandboxed`](/configuration/machine) keeps `yolo`; so does a runtime that isolates.
- On the host the agent is told to change no code and to propose a ticket instead.
- It has the bakers.build tools and writes only in the thread's project. Addon tools such as `ddev` need a ticket.
- No hook, worktree or workflow step runs, and no transcript is stored.
- End your running threads before you change the runner's executor or herdr session: the runner does not find their terminals there and ends them.
- After a restart of the runner the agent keeps running. A restart of the machine ends the agent, but [not always the thread](/addons/bakers-ui/usage#threads).
