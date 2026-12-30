---
name: bb-thread
description: Use when a conversation with a person turns to a topic of its own that needs several rounds, to propose a bakers.build thread for it; or when a person asks to open, rename, end, resume or delete a thread.
---

# Threads

A thread is an agent conversation of its own, in its own terminal on the person's runner. Open one
when the person asks for it or says yes to your proposal. Call its tools through
[tools](../bb-workflow/references/tools.md).

## Propose

A **topic of its own** differs from what this conversation is about and needs several rounds. A
short question or a single task is not one: answer it here and leave threads unmentioned. In a
thread, its own topic is the current one.

1. Check, without mentioning it, that all of these hold; otherwise go on here:
   - A person answers in this session. In a ticket run nobody does.
   - They have not said no to a thread for this topic. One no settles the topic.
   - `bakers_thread_create` is available.
   - `bakers_user_read` shows an `online` conductor of theirs in this project.
2. Read `bakers_thread_list` for the project. A thread that fits already is the one to name:
   see [A thread that fits](#a-thread-that-fits).
3. Ask **one question** that names the topic and the thread title, then wait for the answer. If the
   topic will change files, the same question offers a worktree of its own.

Yes: [open it](#open). No: go on with the topic here.

## Open

1. Write the context, at most 8,000 characters: the goal, where it stands, decisions with their
   reasons, open questions, and the files and links to start from. Everyone who reads the project
   reads it, so replace credentials and personal data with where to find them.
2. Show the person the full context. Their yes, or their request, covers creating it.
3. Call `bakers_thread_create` with the conductor, title and context, the ticket if it is about
   one, and `worktree` if they agreed to it; then `bakers_thread_start`. Several conductors of
   theirs are online: ask which. From inside a thread the runner refuses worktree and labels.
4. Say where it is: a terminal named `Thread: <title> · <first 8 characters of the UUID>` in their
   terminal client. Then return to the topic of this conversation.

If `bakers_thread_read` shows it `ended`, pass on its `reason`.

## A thread that fits

| State | Offer |
|---|---|
| `new` | Add what is missing to its context with `bakers_thread_update`, then start it. |
| `waiting`, `running` | Its terminal name and a text to paste there: no tool sends a message into it. |
| `ended` | Resume it with `bakers_thread_resume`, and a text to paste. |

## Change

Find the thread with `bakers_thread_list`; if several match, ask which.

- **Rename:** `bakers_thread_update` with `title`, in every state. Ticket and context change only
  while it is `new`.
- **End, resume:** `bakers_thread_end`, `bakers_thread_resume`.
- **Delete:** `bakers_thread_delete`, for a `new` or `ended` one. First ask, saying that its
  conversation can then no longer be resumed; afterwards name the `worktree` the result says stays.

Pass on a refusal with its reason.
