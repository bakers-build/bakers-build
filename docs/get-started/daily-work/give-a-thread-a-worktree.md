# Give a thread its own worktree

**Let an agent try something out before there is a ticket.** The [thread](/get-started/daily-work/talk-in-a-thread) then works on its own branch, and your checkout stays as it is.

**You need:** a runner that can run threads.

1. **Ask for the worktree when you create the thread.** You cannot add or remove it later. In `bakers ui`, set **Worktree** to `yes` in the [**New thread** form](/addons/bakers-ui/usage#threads), or ask your agent:

   ```text
   Create a thread "Try a faster build" on my runner with its own worktree and start it.
   ```

   The runner creates a new branch `thread/…` and a worktree for it: from the ticket's branch when the thread is about a ticket, else from the project's default branch.

2. **Talk it through.** The agent is told to change and commit only there, to push only this branch and never to merge.

3. **Turn it into a ticket.** Once you agree, the agent pushes the branch and creates a ticket on it, below the thread's ticket if there is one.

4. **End the thread.** Until then the ticket waits with *thread still open*. Then its run continues on the pushed commits and opens the pull request.

**Done when:** the thread is *ended* and the ticket runs.

**Next:** [follow the ticket](/get-started/daily-work/follow-a-ticket) to its pull request.

## What happens to the worktree

- **Removed,** with its local branch, when no file is uncommitted or untracked and every commit made there is on the remote. Files that Git ignores do not count, and neither does a separate repository in an ignored folder: **it is deleted with the worktree.** So is a worktree moved there without `git worktree move`.
- **Kept** otherwise, or when the runner cannot check. Reasons are also an amended commit whose first version was never pushed, an initialized submodule, another repository among its tracked or untracked files, another worktree of the project inside it, an unfinished rebase or merge, a lock (`git worktree lock`), or a move. `bakers_thread_read` shows the branch, the reason and the last known path. A later ticket on the branch works in that worktree and keeps its files, unless it was moved.

**In a sandbox,** the ticket's run takes uncommitted files along. Where it would lose an unfinished rebase or merge, commits on no branch or other work `git status` does not show, it fails with path and reason. Save that work and remove the worktree, or use the host.

If the worktree cannot be created, the runner is too old or a `runtime:` label names a [runtime that isolates](/configuration/slot-catalogs#a-thread-s-sandbox), the thread ends with the reason. It never runs in your checkout instead.
