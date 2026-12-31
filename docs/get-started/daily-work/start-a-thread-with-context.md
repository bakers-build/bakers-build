# Start a thread with context

**Let a new [thread](/get-started/daily-work/talk-in-a-thread) go on from what you already settled,** instead of explaining it again.

**You need:** a runner that can run threads.

1. **Ask your agent** in the conversation you are in:

   ```text
   Open a thread for the login change and give it what we settled so far.
   ```

   It writes the context, shows it to you and then creates and starts the thread. In `bakers ui`, enter it yourself under [**Context**](/addons/bakers-ui/usage#threads).

2. **Open its terminal.** The agent there goes on from the context.

**Done when:** the thread is *running* and its first answer builds on the context.

The context holds up to 8,000 characters: the goal, what is settled, what is open, which files matter. You can change it until the thread starts. bakers.build stores it with the thread and **everyone who can read the project can read it**, so put no credentials or personal data in it.

## Let your agent propose one

With the [bakers skills](/skills-and-workflows/), your agent asks once whether to open a thread when a conversation turns to a topic of its own. It creates none unasked, and a no settles the topic. It needs an online runner of yours in the project.

It proposes on its own only if the harness shows it the skill's description. In your own session, not one the runner starts:

| Harness | Sees skill descriptions |
|---|---|
| `claude`, `grok`, `opencode`, `pi`, Kimi | yes |
| `codex` | by name only from version 0.176.0 on; `omit_skill_descriptions = false` under `[features]` in its configuration brings the descriptions back |

This is what each harness documents or its source says; your own settings can hide a skill. In a [read-only thread](/addons/agents/read-only-threads), Codex loads no skills.

Without it, ask for a thread by name.

## Rename or delete it

- **Rename:** press `e` on the thread in `bakers ui`, or ask your agent. An open terminal keeps the old name.
- **Delete:** press `d` on a thread that is *new* or *ended*, or ask your agent. The thread and its runs are gone and **its conversation can no longer be resumed**. A [worktree that was kept](/get-started/daily-work/give-a-thread-a-worktree#what-happens-to-the-worktree) stays; the confirmation names it.

Only the runner's owner can do this; once the runner is deleted, the thread's owner can delete it.

## What an agent in a thread can do

It can open, rename, end, resume and delete threads of its project, but none with a worktree or labels, and it cannot end or delete itself. In a runtime that isolates it opens none.
