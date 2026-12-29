# Talk to an agent about a ticket

**Start a [thread](/get-started/daily-work/talk-in-a-thread) at a ticket and the agent knows it,** for example to split an epic. It works at every ticket, also a closed one.

**You need:** what [every thread](/get-started/daily-work/talk-in-a-thread) needs.

1. **Start it at the ticket.** Open the ticket in `bakers ui` and press `n` on its [**Threads** tab](/addons/bakers-ui/usage#threads), or ask your agent:

   ```text
   Create a thread "How do we split this?" about BB-12 on my runner and start it.
   ```

   At an epic or a ticket with children, `n` works on the **Overview** too, which names the newest three threads.

2. **Talk it through** in the thread's terminal. With [herdr](/addons/bakers-ui/usage#where-herdr-opens-a-thread) it is a tab beside the ticket's runs when the ticket has a worktree on the runner's machine; otherwise, and with other clients, the thread opens as one of the project. The agent is told the ticket's identifier, title, type and state, and the identifier, title and state of each direct child you may read. It is asked to read the ticket before it answers.

3. **End the thread** when you are finished.

**Done when:** the thread is *ended*. It stays in the ticket's **Threads** tab and in the project's.

## Good to know

- **New tickets:** at an epic, a ticket the agent creates becomes the epic's child, unless you name another parent or none. At other tickets the agent names the parent itself.
- **Which files it reads.** In the ticket's worktree the agent starts there, read-only, so it reads the ticket's code. If the ticket ran in a sandbox, it starts in the project checkout and is told where the worktree is: settings that a sandboxed run wrote must not start anything on your machine. Your agent may ask before it reads there.
- **Stay in one session.** After `/new` in the ticket's worktree, Codex and OpenCode can add your talk to a run's log.
- **The worktree waits for you.** With herdr, a closed ticket's worktree stays until its threads on that runner end. A run that would move the worktree into or out of a sandbox waits too, and the ticket says so.
- **The ticket's state stays yours.** The runner refuses to let the thread change it. Adding links and working on other tickets go on as usual.
- If the ticket cannot be read when the thread starts, the thread ends with the reason.
- If the ticket is deleted, the thread stays, as one of the project.
