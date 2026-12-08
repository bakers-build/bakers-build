# bakers ui

`bakers ui` is bakers.build's terminal cockpit: it opens on **My work**, your open assigned tickets, and adds projects, ticket lists, ticket and run detail and runners, all against one control plane.

This page covers how the cockpit connects and what each screen shows; a first walk-through is in [Terminal UI](/addons/bakers-ui/usage).

## Synopsis

```
bakers ui [target] [--ticket <id>] [--project <id>] [--run <uuid>] [--here]
        [--view <mode>] [--config <path>] [--connection <id>]
        [--workspace <name|uuid>] [--yes] [--print-config]
```

| Option | Effect |
|---|---|
| `target`, `--ticket`, `--project`, `--run`, `--here` | Open one thing; at most one per call ([deep links](#synopsis)) |
| `--view <mode>` | How a ticket renders: `full`, `teaser` or `board_card` |
| `--config <path>` | Connection file to use; wins over every other selector |
| `--connection <id>` | Named connection from `~/.bakers/connections` |
| `--workspace <name\|uuid>` | Workspace for this run only |
| `--yes` | Never prompt for a workspace |
| `--print-config` | Print the resolved connection and exit |

The renderer needs the Bun runtime that `@bakers-build/addon-bakers-ui` installs, so `bakers ui` re-runs itself under it (`--print-config` stays on Node); `BAKERS_UI_NO_BUN=1` uses Node 26.1 or later with `--experimental-ffi` instead.

## Which control plane answers

The [connection selection order](/configuration/connection#which-connection-is-used) is shared with the CLI. Explicit selectors override the checkout selector and defaults.

When an unexpected server answers, `bakers ui --print-config` shows the connection file, its `selection`, `base_url` and `bb_dir`. Precedence in full: [Connections](/configuration/connection).

## Which workspace

Inside a checkout the workspace comes from `project.workspace` in the project config, otherwise from the connection; `--workspace` overrides both for one run. `W` opens the workspace picker, and `Enter` restarts the cockpit with `--workspace` set to the choice. The switch lasts for that run and writes no configuration file.

## Navigation - six scopes

Navigation has six tab scopes. Tabbed screens show the bar for their current scope; compact ticket views, forms and run detail have no separate tab bar. `Tab`/`Shift-Tab` cycle the tabs of the current level, and a **left click on a tab** goes straight to it; tabs have no letter shortcuts.

| Level | Tabs |
|-------|------|
| Root | **My work** · **Projects** · **Members** (workspace lead only) · **Machines** |
| Project | **Overview** · **Tickets** · **Runs** · **Runners** |
| Ticket | **Overview** · **Runs**, plus enabled tabs such as **Artifacts**; a message addon is an Overview card |
| Workspace member | **Overview** · **Tickets** · **Runs** |
| Machine | **Overview** · **Runners** |
| Runner | **Overview** · **Held work** · **Assigned** · **Log** |

**A list only opens.** `Enter` (or a click) opens the row's own detail; no key acts on a row. The ticket **Addons** tab is the exception.

Run detail has no bar; `Esc` returns to the preceding screen. An addon places a tab with `weight` or `before`/`after` anchors: see [Adding a screen as a tab](/addons/bakers-ui/tabs) and [Addons](/addons/configure-addons).

**Every bar is drawn in the same row**, under the header box, and is clickable where it is drawn and only at its own level: on root **Projects** a click at the column where the project bar's `Runs` would sit is inert, because that bar is not there. On the ticket screen the same column may fall inside ` Runs `, opening that tab, but still reaches no project screen. Workspace Member **Overview** shows the person's username, position and About me.

The root **Members** tab is available to workspace leads.

## The ticket page

**Overview** is the web ticket page, placed as the web places it. The main column holds the web's zones in order: **Description**, **Acceptance criteria** (the newest `acceptance` comment), **Runs** (a summary line, the run trail when expanded), **Documents** (one tab per kind the ticket has: **Summary**, **Spec**, **Plan**, **Test plan**, **Review**, each the newest comment of exactly that `bb_comment_type`, then one tab per other type the ticket has, such as qualification or coding, newest first). Each comment type appears exactly once, as its newest comment; the web's Comments zone with the older comments has no place here. Every text body starts collapsed to five lines with a `… +N more lines` row; `Enter` or a click on that row opens it, and the row then reads `… less`.

The **Details** card stands beside the main column at 100 columns or wider and below it when narrower. It follows the web's inspector: **Reviews**, **Properties** (assignee, reviewers, runner, priority, estimate, labels, recipe, type, parent, blocked by, origin) and **Code** (branch, base branch, environments), then **Relations** (the ticket's web address, pull or merge requests and other links, each one line `* <title>` (`pull request` or `link` when untitled) with the URL as its terminal hyperlink, then sub-tickets and referenced tickets) and **Status** (closed, frozen, stall, time spent, created, changed, created by). A click on a related ticket opens it. Where a terminal cannot follow the web, the package README lists the difference under *Terminal deviations*.

The header box keeps the identifier, title, labels, state, **Assigned** and **Created by** (the ticket's owner, `unknown` without one) on screen while the body scrolls.

The ticket's **labels** and its **state** are full-width rows of the header box, in that order under the title (`Labels: agent:claude`, `State: working`). Each is its own row rather than appended to the title, because a too-narrow terminal truncates a shared row and they would appear or vanish by terminal width.

A piped render has no header box, so it opens with a State section, then prints the zones and the Details groups in order.

### Markdown bodies render as Markdown

Every Markdown body on the ticket page (the description, the acceptance criteria, every document and every comment) is rendered as Markdown within the terminal's capability: on Overview and in `bakers ui <id> | cat`, where the parsed text prints without styles. Nothing else is parsed: state, labels, runs, links, branch rows and the cockpit's own marker rows stay plain.

Rendered: headings, `**strong**`, `*em*`, `~~struck~~` (dim), code, lists, quotes, rules and `[text](url)` (shown as `text (url)`). GFM tables, setext headings, reference links, footnotes and raw HTML are shown raw. `__strong__` is raw too, because it cannot be told apart from `__init__`; write `**strong**`.

**Fences, exactly.** A backtick fence's info string may not hold a backtick, so ```` ```code``` ```` is **not** a fence: it is an ordinary line carrying a code span. A `~~~` fence has no such restriction. An **unterminated** fence loses its opening row along with every other fence row, and everything after it is fenced content to the end of that body, never past it. CRLF and a lone CR are normalised to LF before parsing, so a description typed into the web form **renders identically** to one written with Unix line endings. Only markers the renderer matched are removed; anything it cannot resolve comes back as written.

### Runs

The ticket's **Runs** tab lists its runs as selectable rows, newest started first. `Enter` (or a click) opens the **run detail**: the ticket's address and its pull requests, one `* <URL>` terminal hyperlink each (a pipe prints them), state, timing, footprint (tokens, tool calls, agent turns), worktree and the full, scrollable **Log** and **Error log**.

The project and member **Runs** tabs list runs, newest first, 20 per page; `Enter` opens the run detail. A `running` or `claimed` run with a heartbeat older than 600 seconds, or a lapsed claim lease, shows as `stale`. Lists state `N of M ticket(s)`: rows on screen of all rows matching the filters, `M` from the server's `meta.count`, or `?` when it reports none.

### Editing a ticket

On a ticket, `e` opens the `✎ Edit ticket` popup: assignee, runner, estimate, spent, **Parent** and **Labels**. **Save** (`Ctrl+S`) never writes the state. A closed ticket's popup is read-only.

### Cancelling and restarting

Each cancel or restart asks first in the same confirmation dialog. Its buttons **Confirm** and **Close** (**OK** and **Cancel** for Restart runs) sit under the question, with the first focused. A Restart runs list starts with every ticket checked: `↑`/`↓` moves and `Space` checks or unchecks. `←`/`→` or `Tab` moves between them and `Enter` presses the focused one. `Esc` closes like Close and writes nothing. A refused write shows the server's message and keeps the dialog open.

| Key | Where | What confirming does |
|---|---|---|
| `x` cancel ticket | Overview of a ticket that is neither `done`, `cancelled` nor closed | Writes only `state: cancelled`. |
| `x` cancel run | Run detail, for a run in `claimed` or `running`, or the ticket's newest run when it failed | Sets that run to `cancelled`. |
| `r` restart runs | Overview of an open ticket that is not frozen | Cancels the ticket's `claimed` or `running` runs and its newest run when that failed; the dialog names them, or says there is no run to restart. |
| `r` restart runs | Overview of a machine you own, or of its runner | Lists the tickets with such runs, all checked, frozen ones left out; OK cancels the runs of the checked tickets, noting `cancelled by <you>: Restart runs (<level> <name>)` in the error log, and each ticket gets one fresh run. Offline, cleanup and fresh runs follow its next start. |

The dialogs list through `bakers_run_list` (`restartable`); Cancel run uses `bakers_run_cancel`, Restart runs `bakers_ticket_restart`, which restarts the checked tickets as they are at OK.

## The runner sections

**Machines** lists your machines with status, active runs and runner count; `Enter` opens the machine: **Overview** (the same facts and host key, `r` Restart runs for the owner) and **Runners**.

`Enter` on a Runners row opens the runner. Four tabs share one read of it:

- **Overview**: status, last-seen age, Autostart, machine, project, workspace path, PID, and load `<current>/<max>` of the shared host budget. `s` starts and `x` stops a runner of this machine (others are view-only); `r` restarts its runs for the machine's owner; `e` edits **Autostart** (owner).
- **Held work**: its runs in state `claimed` or `running`; `Enter` opens the run detail.
- **Assigned**: its open tickets.
- **Log**: the tail of its `log.txt` when this machine owns it, else a note that it runs on another machine.
