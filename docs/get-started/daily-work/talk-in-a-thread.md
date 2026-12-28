# Talk to an agent in a thread

**Ask an agent about the project without creating a ticket.** A thread runs on your own runner. Its agent reads the project checkout; to let it change something, [give it its own worktree](/get-started/daily-work/give-a-thread-a-worktree).

**You need:** a running runner of your own with [herdr](/addons/herdr#threads), [herdr-core](/addons/herdr-core#threads), [Orca](/addons/orca#threads) or [Rex](/addons/rex#threads), and a default agent that can [hold a conversation](/addons/agents#good-to-know).

1. **Start it.** Ask your connected agent:

   ```text
   Create a thread "Why is the build slow?" on my runner and start it.
   ```

   It calls `bakers_thread_create` and `bakers_thread_start` ([tools](/cli/tools)).

2. **Open its terminal.** The name starts with `Thread` and carries the title. The executor pages above say how to open it, also over SSH.

3. **End it.** Ask your agent to end the thread. The runner closes the terminal shortly after. Closing the terminal yourself does not end the thread.

**Done when:** the thread is *ended*. An ended thread cannot start again. If it ended by itself, `bakers_thread_read` returns the `reason`.

## Good to know

- Without its own worktree the agent [starts read-only](/addons/agents/read-only-threads), also when it is set to `yolo`. It proposes a ticket instead.
- A thread needs no free place on the machine and runs on the host, also where tickets run isolated. There a `yolo` agent runs in `system` mode, so your own settings of the harness decide what it asks. [`runtime.allow_unsandboxed`](/configuration/machine) keeps `yolo`.
- It has the bakers.build tools and writes only in the thread's project. Addon tools such as `ddev` need a ticket.
- No hook or workflow step runs, and no transcript is stored.
- After a restart of the runner the agent keeps running. After a restart of the machine it is gone, and the thread stays *running* until you end it.
