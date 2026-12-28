# Talk to an agent in a thread

**Ask an agent about the project without creating a ticket.** A thread runs on your own runner. Its agent reads the project checkout, or works in a worktree of its own when you ask for one.

**You need:** a running runner of your own with [herdr](/addons/herdr#threads), [herdr-core](/addons/herdr-core#threads), [Orca](/addons/orca#threads) or [Rex](/addons/rex#threads), and a default agent that can [hold a conversation](/addons/agents#good-to-know).

1. **Start it.** Ask your connected agent:

   ```text
   Create a thread "Why is the build slow?" on my runner and start it.
   ```

   It calls `bakers_thread_create` and `bakers_thread_start` ([tools](/cli/tools)).

   To let the agent try something out, ask for a worktree when you create the thread; you cannot add one later:

   ```text
   Create a thread "Try a faster build" on my runner with its own worktree and start it.
   ```

2. **Open its terminal.** The name starts with `Thread` and carries the title. The executor pages above say how to open it, also over SSH.

3. **End it.** Ask your agent to end the thread. The runner closes the terminal shortly after. Closing the terminal yourself does not end the thread.

**Done when:** the thread is *ended*. An ended thread cannot start again. If it ended by itself, `bakers_thread_read` returns the `reason`.

## Without a worktree

- The agent is started without write access, also when it is set to `yolo`: it reads the project and has no way to change a file. It proposes a ticket instead.
- The harness enforces this, not the operating system. [Each harness](/addons/agents#good-to-know) says how; one without a read-only mode ends the thread with that reason.

## With its own worktree

- **Start.** The runner creates a new branch `thread/…` and a worktree for it, from the ticket's branch when the thread is about a ticket, else from the project's default branch. Your checkout and the ticket's worktree stay as they are. If that fails, or the runner is too old, the thread ends with the reason.
- **Rules.** The agent is told to change and commit only there, to push only this branch and never to merge.
- **Hand over.** Once you agree, the agent pushes the branch and creates a ticket on it, below the thread's ticket if there is one. The ticket waits with *thread still open* until you end the thread; then its run continues on the pushed commits and opens the pull request.
- **End.** The runner removes the worktree and its local branch when no file is uncommitted or untracked and every commit is on the remote. Otherwise, or when it cannot check, both stay. Files that Git ignores do not count.
- **Find kept work.** `bakers_thread_read` shows the branch and, for a kept worktree, its path and the reason. A later ticket on the branch works in that worktree and keeps its files.

## Good to know

- A thread needs no free place on the machine and runs on the host, also where tickets run isolated. There a `yolo` agent runs in `system` mode, so your own settings of the harness decide what it asks. [`runtime.allow_unsandboxed`](/configuration/machine) keeps `yolo`.
- It has the bakers.build tools and writes only in the thread's project. Addon tools such as `ddev` need a ticket.
- No hook or workflow step runs, and no transcript is stored.
- After a restart of the runner the agent keeps running. After a restart of the machine it is gone, and the thread stays *running* until you end it.
