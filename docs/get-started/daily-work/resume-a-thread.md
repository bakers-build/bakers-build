# Resume an ended thread

**Go on where the conversation stopped.** Your runner opens the same conversation of a [thread](/get-started/daily-work/talk-in-a-thread) with the same agent in the same folder.

**You need:** an ended thread on your own runner, on Linux, with claude or grok as its agent.

1. **Resume it.** Press `r` on the ended thread in [`bakers ui`](/addons/bakers-ui/usage#threads), or ask your agent:

   ```text
   Resume the thread "Why is the build slow?".
   ```

   The agent calls `bakers_thread_resume` ([tools](/cli/tools)).

2. **Open its new terminal** and go on. The runner sends no message, and a read-only thread stays read-only.

**Done when:** the thread is *running* and shows the earlier messages. Repeat it as often as you like.

## If it ends again

The runner never opens an empty conversation instead. The thread's detail shows the reason:

| Reason | What to do |
|---|---|
| The old agent or a process it started, such as a dev server, still runs. | End the named processes yourself, then resume again. |
| The conversation is gone or never began. | Start a new thread. |
| The agent is no longer in the machine's catalog, or a label names another. | Add the agent again. |
| The thread ran in a runtime that isolates. | Start a new thread: its copy and conversation are deleted. |
| It worked in the ticket's worktree, which is gone. | Start a new thread. |
| The runner is too old. | Update it. |

## Its own worktree

A [worktree](/get-started/daily-work/give-a-thread-a-worktree) that was kept is used as it is. A removed one comes back at its path and branch with the pushed commits. The resume is refused, and your files and branches stay as they are, when

- the branch is gone from the remote, or your local branch lacks commits that are there;
- another worktree has the branch, or something else is at the path;
- the `worktree_dir` setting changed, and the worktree was removed or is not on its branch. The runner removes a new one it made elsewhere, or names its folder;
- a ticket has the branch: go on in the ticket.

## Good to know

- The conversation is only on the runner's machine. bakers.build stores none, so a [deleted](/get-started/daily-work/start-a-thread-with-context#rename-or-delete-it) thread cannot be resumed.
- After `/clear` Claude goes on in a new session. A resume opens the part before it.
- An agent with a home of its own, for example for plugins, may get a new one when a plugin's version changes. The conversation then counts as gone.
- The runner recognizes old processes by their environment and misses one that cleared it.
