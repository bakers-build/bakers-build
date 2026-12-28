# Talk to an agent in a thread

**Ask an agent about the project without creating a ticket.** A thread runs on your own runner, in the project checkout.

**You need:** a running runner of your own with [herdr](/addons/herdr#threads), [herdr-core](/addons/herdr-core#threads), [Orca](/addons/orca#threads) or [Rex](/addons/rex#threads), and a default agent that can [hold a conversation](/addons/agents#good-to-know).

1. **Start it.** In `bakers ui`, opened in the runner's checkout, open the project's **Threads** tab, press `n` and enter a title. Or ask your connected agent:

   ```text
   Create a thread "Why is the build slow?" on my runner and start it.
   ```

   The agent calls `bakers_thread_create` and `bakers_thread_start` ([tools](/cli/tools)).

2. **Open its terminal.** The name starts with `Thread` and carries the title; the thread's detail in `bakers ui` shows it. The executor pages above say how to open it, also over SSH.

3. **End it.** Press `x` on the thread's detail in `bakers ui`, or ask your agent to end it. The runner closes the terminal shortly after. Closing the terminal yourself ends the thread too, with the reason *its terminal is gone*.

**Done when:** the thread is *ended*. An ended thread cannot start again. If it ended by itself, its detail and `bakers_thread_read` show the reason.

## Good to know

- A thread needs no free place on the machine and runs on the host, also where tickets run isolated. There a `yolo` agent runs in `system` mode, so your own settings of the harness decide what it asks. [`runtime.allow_unsandboxed`](/configuration/machine) keeps `yolo`.
- The agent is told to change no code and to propose a ticket instead.
- It has the bakers.build tools and writes only in the thread's project. Addon tools such as `ddev` need a ticket.
- No hook, worktree or workflow step runs, and no transcript is stored.
- After a restart of the runner the agent keeps running. After a restart of the machine its terminal is gone, and the runner ends the thread once it runs again.
- The runner finds the terminal by its name. Do not rename it: the thread would end while its agent goes on.
- An agent that quits in a terminal that stays open leaves the thread *running*. If the runner cannot ask the terminal client, the thread stays *running* too.
