# Use the terminal UI

Open the `bakers ui` cockpit, find a ticket, read it, edit it, and keep the screen current.

**You need:** `bakers` installed and a checkout connected to bakers.build ([Install and sign in](/provision/machine)).

1. **Start it** inside the checkout. `--print-config` names the connection that wins if you are unsure:

   ```sh
   bakers ui
   bakers ui --print-config
   ```

   The cockpit opens on **My work**, your open assigned tickets.

2. **Move between levels.** Tabbed screens show the bar for their level; forms and compact views do not. `Tab` and `Shift-Tab` cycle tabs (a left click works too), `Enter` opens the selected row, `Esc` goes back, `q` quits.

   | Level | Tabs |
   |---|---|
   | Root | My work, Projects, Members (workspace leads only), Machines |
   | Project | Overview, Tickets, Runs, Threads, Runners |
   | Ticket | Overview, Runs, Threads, then addon tabs such as Artifacts; Ports is an Overview message card |
   | Machine | Overview, Runners |
   | Runner | Overview, Held work, Assigned, Log |

3. **Jump straight to something.** One target at most:

   ```sh
   bakers ui <identifier>            # a ticket
   bakers ui '#19'                   # the ticket created from origin issue 19
   bakers ui project:<name>          # a project
   bakers ui run:<uuid>              # a run, over its ticket's Runs tab
   bakers ui --here                  # this branch's ticket, else this repository's project
   ```

   A bare number or bare uuid is refused; prefix it with `ticket:`.

   **Find a ticket by its origin issue**, the issue it was created from. `#19` uses the repository of your projects when exactly one has one (quote it in the shell); `shop#19` names the repository by its last path segment or a unique prefix of it; an issue URL works in any spelling (`http` or `https`, with or without `/-/`, a trailing slash). Issue `19` never matches issue `190`. One ticket opens; several are listed with their `ticket:<uuid>`; an unknown or ambiguous repository prints a message naming the known ones, and two repositories sharing a last path segment need the issue URL. On every ticket list (Tickets, My work, a runner's Assigned, a member's Tickets), `/` reads the same forms besides identifiers, a bare ticket number (`123`) and title words, and so does the search box of the web ticket list.

4. **Read a ticket.** Overview is the web ticket page: description, runs, the documents (summary, acceptance, spec, plan, test plan) as tabs, with a Details card beside them. Runs lists the runs; `Enter` opens one, and `x` there cancels it. `Enter` or `Space` expands the selected entry.

5. **Act on the detail, not the list.** A list only opens: `Enter` (or a click) on a row opens its own detail, and the actions live there. On a ticket press `e`: assignee, runner, estimate and spent, parent and labels. `Ctrl+S` saves. `y` and `Y` copy its identifier and link. `x` cancels the ticket, and on a run detail the run; `r` restarts the ticket's active run. On **Machines**, `Enter` opens a machine; `r` on its Overview restarts the runs of a machine you own, and `r` on a runner's Overview those of a runner whose machine you own. Cancel and restart ask first in a confirmation dialog with the buttons **Confirm** and **Close**; `Esc` writes nothing. A runner's Overview also offers `s` start and `x` stop for a runner of this machine. On the **Threads** tab of a project or ticket, `n` starts a [thread](#threads), `x` on its detail ends it, `r` resumes an ended one, `e` edits it and `d` deletes it.

6. **Reload** with `R`. Anything that can write a file can do the same with `touch .bakers/ui-refresh` inside the project.

Piped output prints the target once and exits, so scripts and agents read what you would see: `bakers ui <identifier> | cat`.

**Done when:** you can open a ticket and read its latest summary. Every screen, filter and key is in the [terminal UI reference](/addons/bakers-ui/reference).

## Threads

The project tab **Threads** lists every [thread](/get-started/daily-work/talk-in-a-thread) of the project, newest first, 20 per page, with title, runner and state. `Enter` opens one: title, state, runner, owner, creation time, and the reason if it failed. Messages stay in the agent's terminal.

The ticket tab **Threads** lists only the threads [about that ticket](/get-started/daily-work/talk-about-a-ticket), with the same keys; a thread created there is about the ticket, and its detail names it. An epic and a ticket with children also show their newest three on **Overview**, where `n` creates one too. If the server is too old to list them by ticket, the tab says so.

The *current runner* is your own runner of the checkout you opened `bakers ui` in, for the open project. With several, it is the first one online, in Overview's order.

| Key | Where | Effect |
|---|---|---|
| `n` | Threads; Overview of an epic or a ticket with children | Opens the **New thread** form. `Enter` creates and starts the thread on the current runner and opens it. Without a running one the form says why and saves nothing. |
| `x` | Thread that has not ended, on your runner of this checkout | Ends it after a confirmation, also while that runner is offline. |
| `r` | Ended thread on your runner of this checkout | [Resumes its conversation](/get-started/daily-work/resume-a-thread) after a confirmation. A refusal shows its reason. |
| `e` | Thread on your runner of this checkout | Opens the **Edit thread** form: the title in every state, the context only while the thread is new. `Ctrl+S` saves. |
| `d` | New or ended thread on your runner of this checkout; one whose runner was deleted | Deletes the thread and its runs after a confirmation. Its conversation can no longer be resumed; the confirmation names a [worktree that stays](/get-started/daily-work/give-a-thread-a-worktree). Without a runner only the thread's own owner may, and the server refuses everyone else. |

The **New thread** form has four fields; only the title is required:

- **Title**: up to 255 characters.
- **Context**: what the agent should know when it starts, up to 8,000 characters. A pasted text keeps its line breaks. Everyone who reads the project can read it, so put no credentials or personal data in it.
- **Worktree**: `no` or `yes`, `no` at first. `yes` gives the thread [its own worktree](/get-started/daily-work/give-a-thread-a-worktree).
- **Labels**: the labels of the workspace, none selected at first. `agent:<alias>` and `runtime:<alias>` [choose the agent and the runtime](/get-started/daily-work/talk-in-a-thread#choose-the-agent-and-the-runtime).

`Tab`, `↑` and `↓` change the field, `←` and `→` change the worktree or move among the labels, `Space` selects a label, and `Enter` creates from every field, also from the context. If the labels cannot be read, the form says so, and a thread without labels can still be created. If the server refuses, the form shows the reason and keeps your entries. The form does not check aliases: an unknown one, or a worktree with a runtime that isolates, ends the thread, and its detail shows the reason.

- **Running** shows the name of its terminal. Look for the id at the end in your terminal client, in herdr [in the place its work belongs](#where-herdr-opens-a-thread); herdr-core writes the rest differently. `bakers ui` opens no terminal itself. While the runner is offline, the state is marked *not checked*.
- **New** means created but not started. The refusal is shown once, right after creating; delete the thread and create another.
- Threads on any other runner are listed without actions, your own ones included; only one whose runner was deleted offers `d`.

A running thread whose terminal is gone, for example because you closed it, ends by itself with the reason *its terminal is gone*.

- The runner finds the terminal by its name, in herdr-core by a label. Do not rename it: the thread would end and lose its sandbox copy or [its own worktree](/get-started/daily-work/give-a-thread-a-worktree), which stays only when it holds unsaved work. On Linux its agent ends too; on macOS it goes on without its bakers.build tools.
- After a restart of the machine or of the terminal client the agent is gone. If the client restores the terminal with an empty shell, as herdr can, the thread stays *running* until you end it. Then you can resume it.
- End your running threads before you change the runner's executor or herdr session. The runner looks only in the new place, so it would end them.
- If the terminal client cannot be asked, the thread stays *running*. So does one whose agent quit in a terminal that is still open.

### Where herdr opens a thread

[herdr](/addons/herdr#threads) opens a thread where its work belongs, without taking the focus:

| Thread | Place | Ending it closes |
|---|---|---|
| of the project, also in a sandbox copy | a tab in the workspace of the main checkout | its tab |
| [about a ticket](/get-started/daily-work/talk-about-a-ticket) | a tab in the workspace of the ticket's worktree, beside its runs; without a worktree on this machine, in the main checkout | its tab |
| with [its own worktree](/get-started/daily-work/give-a-thread-a-worktree), also about a ticket | an entry of its own below the main checkout | its workspace |

If the workspace is not open, the runner opens it. It stays when the thread ends, also when the thread's tab was the last one: a plain tab takes its place. A thread that an earlier version opened in a workspace of its own is still found and closed.
