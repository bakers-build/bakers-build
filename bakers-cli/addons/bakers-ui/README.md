# @bakers-build/addon-bakers-ui

The bakers.build terminal UI: a dropsh `tui` renderer plugin (`bakers ui`). It opens on
**My work**, the current operator's open assigned tickets, and also shows
project current work, a searchable/filterable ticket list, and ticket
detail.

## Navigation — six scopes

Navigation has six tab scopes. Tabbed screens show the bar for their current
scope; compact ticket views, forms and run detail have no separate tab bar. `Tab`/`Shift-Tab` cycle the tabs of the current level, and
a **left click on a tab** goes straight to it; there are no letter shortcuts for
tab navigation.

| Level | Screens | Tabs |
|-------|---------|------|
| Root | Personal work, projects, machines, and workspace members for leads | **My work** · **Projects** · **Members** (workspace lead only) · **Machines** |
| Project | Project-scoped screens | **Overview** · **Tickets** · **Runs** · **Runners** |
| Ticket | Independent ticket screens | **Overview** · **Planning** · **History** · **Runs**, plus enabled tabs such as **Artifacts**; a message addon is an Overview card |
| Workspace member | A selected workspace member, for workspace leads only | **Overview** · **Tickets** · **Runs** |
| Machine | A selected machine, reached with Enter from Machines | **Overview** · **Runners** |
| Runner | A selected runner, reached with Enter from any Runners list (a machine's, or a project's) | **Overview** · **Held work** · **Assigned** · **Log** |
| — | Run detail | none — `Esc` returns to the preceding screen |

Built-in and addon tabs are derived from the same route registry. Addons can
insert a normal screen into any of these scopes using `weight` (10, 20, 30, …),
with intermediate values such as 25 or optional `before` / `after` anchors. See [Adding a screen as a tab](docs/tabs.md) for registration, placement,
validation and migration examples.

Project **Overview** shows the project and its current work; Workspace Member
**Overview** shows the person's username, position and About me. Ticket Overview remains populated and unchanged.

**Every bar is drawn in the same row** — under the header box (BB-346). The
ticket detail's sections used to be drawn *inside* that box, as its last content
row, which made the ticket screen the one screen with a bar in a different place;
they are now ordinary entries of the `ticket` level and the chrome draws them like
any other level's. That move was `chromeHeight`-neutral — two content rows plus a
bar row is the three content rows the box used to have — and BB-369's **state**
row then added one, so the ticket screen's header box is five rows
(frame · title · **labels** · **state** · frame) plus the bar row, one row taller
than before that row existed, and the run detail screen's is the plain four with no
bar. Every screen's chrome height is derived from the rows it actually writes
(`headerRowCount()` = `childrenOf(header).length`, before Yoga runs), which is what
keeps a click on the row it points at — and why the state row costs one body row on
every ticket detail.

**Chrome colours (BB-375).** Indexed palette only (`src/lib/theme.ts`): body
is a rounded **BORDER** frame with **no** fill (content scrolls inside);
active/selection wash **237**, ordinary text / borders **245**, highlight /
border emphasis **231**, active / selection fg **15** (full white). Header, tab bar and
footer have **no** background fill. No cyan slots. Interactive TTY boots show a
timed **bakers.build** splash (`SPLASH_MS = 500`); piped / non-TTY runs never
enter it, and injected-renderer harnesses skip it by default. The wordmark uses
the `block` ASCIIFont from 125 columns, `tiny` from 70 and plain text below, so
the frame never wraps or clips.

Each ticket tab is an independent screen and route. Switching tabs performs
router navigation without adding a back-history entry. Each screen retains its
own cursor and expansion state. Ticket documents are shared through a
session-scoped, memory-only store: a tab loads only missing relationships;
refresh invalidates the active ticket data, and writes update the store.

Piped full-ticket output follows the same weighted tab order: one title, then
Overview, Planning, History, Runs and enabled addon reports. Each screen contributes
its own block, including fields it shares with another screen. Compact ticket
views continue to print only their own fields.

Each bar is clickable where it is drawn, and only ever at its own level: on root
Projects a click at the column where the project bar's `Runs` would sit is inert,
because that bar is not there. On the ticket screen the same column may fall inside ` Runs `, opening that tab, but still reaches no project screen.

Every project tab is **project-scoped**, so open a project first. The project
Runners tab lists that project's runners. Only registered screens appear
in a tab bar.

The root **Members** tab is registered only for a confirmed workspace lead; its
member routes use workspace-wide user lists.

## Screens & keys

**A list only opens.** On every list screen `Enter` (or a click) opens the row's own detail: a
ticket row its ticket, a run row its run detail, a machine row its machine, a runner row its
runner. No key acts on a row. List-level controls stay: filters, search, paging, `R` reload and
`W` workspace. The actions live on the detail screens: `e`, `y`/`Y`, `x`, `r` and `f` on a ticket,
`x` on a run detail, `r` on a machine's Overview, `e`/`r`/`s`/`x` on a runner's Overview. The ticket
**Addons** tab is the one exception: its rows are the actions.

| Screen | Keys |
|--------|------|
| Workspace Members | `↑↓` select · `Enter` open member · `Tab`/`Shift-Tab` cycle tabs · `q` quit |
| Projects | `↑↓` select · `Enter` open project · `Tab`/`Shift-Tab` cycle tabs · `q` quit |
| Project | `↑↓` select · `Enter` open ticket · `Tab`/`Shift-Tab` cycle tabs · `/` search · `s` status filter · `t` type filter · `p` parent filter · `x` closed filter · `c` clear · `R` reload · `←`/`→` previous/next page · `Esc` back |
| Ticket | `Tab`/`Shift-Tab` switch section · `↑↓`/`jk` move between the section's entries — Overview, Planning and History select, one per run on Runs — and fall through to the body scroll at either end · `PgUp`/`PgDn` page the ticket body when no modal is open · `g`/`G` first/last entry · `Enter`/`Space` expand the selected entry · `Enter` on a run row opens its run detail · `e` edit ticket (assignee · runner · estimate/spent · parent · labels) · `y`/`Y` copy the identifier/link · `x` cancel the ticket (Overview, Planning, History) · `r` restart runs of an open, unfrozen ticket · each cancel and restart asks in a confirmation dialog with **Confirm** and **Close** buttons, **OK** and **Cancel** for Restart runs (`←→`/`Tab` button · `Enter` press · `Esc` close, writes nothing) · `Esc` back |
| Run detail | `↑↓` scroll · `x` cancel a claimed or running run, or the ticket's newest failed run (confirmation dialog) · `Esc` back to the screen it was opened from · `q` quit |
| Runs | `↑↓` select · `Enter` open the run detail · `Tab`/`Shift-Tab` cycle tabs · `x` closed filter · `R` reload · `←`/`→` previous/next page · `Esc` back |
| Machines | `↑↓` select · `Enter` open the machine · `Tab`/`Shift-Tab` cycle tabs · `R` reload |
| Machine | Overview: `r` restart the runs of a machine you own (confirmation dialog) · Runners: `↑↓` select · `Enter` open the runner · `m` mine · `c` clear · `Tab`/`Shift-Tab` switch tab · `R` reload · `Esc` back |
| Runners | `↑↓` select · `Enter` open the runner · `m` mine · `c` clear · `R` reload · `←`/`→` previous/next page · `Esc` back |
| Runner | Overview: `e` edit autostart of a runner you own (`←→` on/off · `Ctrl+S` save · `Esc` close, writes nothing) · `s` start and `x` stop a runner of this machine · `r` restart the runs of a runner whose machine you own (confirmation dialog) · each reloads the Overview · Held work: `Enter` open the run detail · `Tab`/`Shift-Tab` switch tab · `Esc` back |

### Auto-refresh (`.bakers/ui-refresh`)

An interactive cockpit inside a project watches that project's `.bakers/` directory. To say that its
data may be stale, create or update the signal file:

```
touch .bakers/ui-refresh
```

The content is meaningless; the file's modification time is the signal. A bump runs the same reload
as `R` on the active screen, while keeping manual `R` available. The footer reads
`R reload (auto) ·` while the watcher is live and `R reload ·` without one.

Events closer together than 300 ms are coalesced into one reload, and a continuous stream waits until
it pauses for one window. A screen that declares no reload — including forms, the project picker and
popups — is not reloaded, and a bump is not remembered for later. Piped runs build no watcher, nor does
a cockpit without a resolved project `.bakers/` directory. The transient signal file is git-ignored.

The runner touches it in the checkout when a run is claimed. It touches it in the checkout and in
the run's worktree when a run starts, fails or is finalised, and after a run's agent writes a ticket
through the runner's tools. Changes
made on the web, on another machine or by a remote runner still need `R`; there is no polling.

`Tab`/`Shift+Tab` mean two different things, and which one you get depends on
what is on screen. On a **screen** they cycle that level's tab bar, as the rows
above say. Inside a **modal form** — the Who picker, the
parent filter, the assignment edit — they move the form's own cursor instead,
mirroring `↓` and `↑` exactly: forward and back through the fields, and — on the
**parent filter**, the one picker that tells the key module how many fields it
has — through its suggestions. The **Who picker** is the same one-field shape but
does not tell it, so there both keys stay field moves, and a form with one field
has nowhere to move them: they do nothing. That gap is real and small, and left
to its own ticket — telling the key module would change behaviour on a screen
outside the surface that needed the key. A modal form has no tab bar of its own,
so nothing is shadowed; the tab bar belongs to the screen underneath and comes
back when the form closes.

The `✎ Edit ticket` popup edits assignee, runner, estimate, spent, **Parent**
(project-scoped autocomplete, clearable, never offering the open ticket as its
own parent), **Type** and **Recipe** (clearable single selects from the `type` /
`recipe` vocabularies) and **Labels** (multi-select from `label`). Ordinary **Save**
(`Ctrl+S`, or Enter on `[ Save ]`) PATCHes those fields and never writes
`state`. **Cancel ticket** is a second action on non-terminal tickets only
(`done` / `cancelled` omit it); activating it PATCHes only `state: cancelled`
and discards any local field edits — no confirmation step. `Ctrl+S` always
saves even when the cursor is on Cancel ticket. `Esc` closes the popup without
writing (`Esc close` in the chrome). The server remains the only transition
guard — a forbidden cancel comes back as a 422 rendered in the popup.

`bakers ui | cat` prints My work and `bakers ui project:<name> | cat` prints that
project's Overview, following the TTY.

### The ticket sections

**Overview** leads with the **latest summary** (BB-369): the newest comment whose
`bb_comment_type` is `summary` — the phase handoff that says where the work
stands, which is what an operator reads before the ticket's own body. It is a
collapsible entry of its own, above the description, and *"newest"* is
`commentResources()`' total newest-first order (`created` DESC →
`drupal_internal__id` DESC → resource id DESC), the History tab's own, never the
include's arrival order — one function, so the two surfaces cannot name different
comments. Collapsed it shows a five-line extract; `Enter`/`Space` expands it to the
whole comment. The type match is exact and `bb_comment_type` is free text, so a
ticket with no comment typed `summary` — a typo (`summarys`) included — renders the
single explicit line *"No summary comment."*. Section headers have **no
carets**; a click on a header selects and toggles in one step.

**Latest spec**, **Latest plan** and **Latest test** live on the **Planning** tab,
not Overview. Same newest-wins order and exact type match as summary. Each type
always has an entry: when the document is missing the copy is *"No spec comment."*,
*"No plan comment."* or *"No test comment."*, and Planning starts with every
document collapsed.

**Description** follows Latest summary on Overview and **starts expanded**.
Collapsed it uses the same **short summary** of its text: leading blank lines and
leading ATX headings (`## Context`, which every bakers.build body opens with) are skipped,
the run of consecutive non-empty lines that follows is taken, and it is capped at
**5 parsed lines**, then an explicit `… +N more lines` marker when more remains.
Technical details (branch, runner, time, environments — not the assignee) starts
collapsed. Nonempty result **links** sit between Description and Technical details;
empty links are omitted. The **parent** and **related** links are shown in the Overview sidebar's Related tab.
The Related pane lists **source** first — the ticket's `origin` URL (the upstream
issue it was imported from), activatable like the other link rows when it starts
with `http`, and `none` when the ticket carries no origin — followed by **parent**,
**sub-ticket**, **blocked by** and **referenced**.

Overview therefore carries several selectable entries (summary, Description, any
links, Technical details), so its `cursorMode` is `select` rather than `scroll`:
`↑↓` (or `j`/`k`) move the **selection** between them, `g`/`G` jump to the first
and the last, and `Enter`/`Space` acts on the selected one. At either end of the
selection — `↓` on the last entry, `↑` on the first — the arrows **fall through to
the kernel's body scroll** instead, one row per press. `PgUp`/`PgDn` page the
ticket body by almost one viewport when no modal is open. Wheel scrolling is
unchanged.

The header box keeps identifier, title, labels, state, **Assigned** and
**Created by** on screen while the body scrolls. The ticket's **type** and
**recipe** names sit on its meta line beside the labels, and the piped render
lists them as `Type` / `Recipe` sections after `Labels` (`No type.` /
`No recipe.` when unset). Creator has no authoritative
ticket field, so ordinary records show `Created by: unknown`.

A click on a parent, sub-ticket, blocked-by or referenced row of the Related pane
opens that ticket's own detail; there is no inline preview.

**Relationships** lists the parent too, and a **Blocked by** section between sub-tickets
and referenced tickets (BB-369): one identity row `<identifier> · <title>` per
ticket in the open ticket's `blocked_by`, on the same ladder `parentLines()` uses
(sideload → raw uuid, never an empty row), and *"Not blocked."* when there are none.
`loadTicketDetail()` carries `blocked_by` in its include set for exactly that — the
sideload ships `identifier` under the pinned `session` profile. **Sub-tickets** and
**Referenced tickets** deliberately stay **counts**: rows for those need their own
selection and navigation, which is a separate change. A blocker row carries no state
of its own — it would break the row format `Parent` establishes on the same tab, and
the identifier is the jump target.

The ticket's **labels** and its **state** are full-width rows of the header box, in
that order under the title (`Labels: work:code`, `State: coding`) — each its own row
rather than appended to the title, because `fitLine` truncates and a shared row would
make them appear or vanish by terminal width. `Labels: —` when the ticket has none,
`State: —` when it carries no state — `headerState()` uses `||`, not `??`, so an
absent attribute and an empty string are the one case they are for a display row;
`headerLabels()`
and `headerState()` are the one source each surface reads. The header box does not
depend on the open section, which is the point of putting the state there: it stays
on screen on Planning, History, Relationships and Runs alike. It is drawn in `teaser` and
`board_card` too, where it repeats the compact block's own `state` field — accepted
deliberately, because a row conditional on the view mode would branch the
body-window geometry per mode for one row of cosmetics.

`State` and `Labels` are additionally sections of the flat `bakers ui <identifier> | cat`
render that **no tab lists**: the pipe has no header box, so without them it would be
the one rendering that silently lost those facts. `detailSections()`' order — which
is the pipe's — is State, Labels, Parent, Latest summary, Latest spec (when
present), Latest plan (when present), Description, Assignment, Time, Comments,
Sub-tickets, Blocked by, Runs, Referenced tickets, Links, Branch, Environments,
independent of the tab order because `sectionsForTab()` looks each heading up by
name.

#### Markdown bodies render as Markdown

Every `bb_rich` body on the ticket detail — the **description**, the **latest
summary**, **latest spec**, **latest plan**, **latest test**, and **every comment** —
is rendered as Markdown within the terminal's capability: on Overview (open
Description and the summary extract), on Planning, on History, and in
`bakers ui <id> | cat`. Interactive bodies paint through the shared parser and wrap
with `wrapMode: word` inside the parent width; the pipe still prints the parsed
text without styles. All of them go through one function, so they cannot render
differently from one another.

Two kinds of rows inside those sections are **not** bodies and stay plain: the
`— <type> · <author> · <created>` marker Latest summary / Latest spec / Latest plan
open with, and the `— <type> ·` marker each comment opens with. They are the
cockpit's own text, not the author's. Nothing else on the screen is parsed either:
state, labels, assignment, time, the runs table, the blockers, the structured links
list and the branch rows hand over plain text, so a branch called `feat/a_b_c` or a
link title holding a `*` cannot be re-styled or re-spelled.

Interactive Markdown **wraps** at the parent width (`wrapMode: word`), so a long
URL or code token reflows instead of being clipped. The pipe remains unstyled
plain text. A fenced block is still the only piece of block state in the parser:
the fence rows are dropped, the content is indented and not re-parsed. `PgUp` /
`PgDn` page the ticket body; they do not change how a line wraps.

| you write | you see |
|---|---|
| `# …` … `###### …`, optional closing `#`s | the markers gone, the whole row **bold** |
| `**strong**` | **strong** |
| `*em*`, `_em_` | *italic* |
| `***both***`, `**_both_**` | ***bold italic*** |
| `~~struck~~` | dim (not strikethrough — see below) |
| `` `code` ``, `` ``code with a ` inside`` `` | the backticks gone, painted with indexed `BORDER` |
| `- item`, `* item`, `+ item` | `• item`, at the item's own indent |
| `- [ ] task`, `- [x] task` | `☐ task`, `☑ task` |
| `1. item`, `1) item` | the marker kept verbatim |
| ```` ``` ```` / `~~~` block, info string or not (with one exception, below) | the fence rows **dropped**, the content two columns in with `BORDER`, and **not** parsed |
| `> quoted`, `>> nested` | `│ ` per level, the quoted text dim |
| `---`, `***`, `___` | a fixed `────────`, dim |
| `[text](url)`, `![alt](url)` | `text (url)` — the address stays in the text |
| `<https://x>` | `https://x` |
| `\*`, `\_`, `` \` ``, `\[`, `\~`, `\\` | the literal character, the backslash gone |
| a bare `https://…` | unchanged, and tappable (OSC 8) |

**What it does not do, and what happens instead.** GFM **tables**, **setext**
headings (`===` / `---` *under* a line), **reference** links and definitions,
**footnotes** and raw **HTML** are shown raw, character for character — a table
needs columns a one-line renderer has none of, and `bb_rich` itself renders a
pipe table as one paragraph anyway. `__strong__` is **also** raw: it is
indistinguishable from `__init__`, and keeping a real identifier intact matters
more than a second way to write bold, so use `**strong**`. `~~struck~~` takes dim
rather than strikethrough, and `*em*` takes italic, because those are the only two
codes the cockpit is willing to put on the wire beyond what it already used —
underline is what a terminal hyperlink looks like and would collide with
`text (url)`. A **collapsed comment header** shows its preview as plain text (the
whole row is drawn bold), and the **pipe** carries no styling at all by definition.

**Fences, exactly.** A backtick fence's info string may not itself hold a
backtick, so ```` ```code``` ```` is **not** a fence: it is an ordinary line
carrying a code span, and it renders as one. `~~~` has no such restriction, so
`~~~a~~~b` does open a fence. An **unterminated** fence loses its opening row
along with every other fence row — that row opens a code block whose info string
is metadata rather than content, and a renderer reading one line at a time cannot
know the closer never comes. Everything after it is fenced content to the end of
that body, and never past it: the fence state is held for one body only, so an
unclosed fence in a comment cannot swallow the next comment.

**Line endings.** CRLF and a lone CR are normalised to LF before anything is
parsed, so a description typed into the control plane's web form **renders
identically** to one written with Unix line endings — the authoring path is not a
second dialect.

The invariant behind all of it: **only markers the renderer matched are ever
removed.** Anything it cannot resolve — an unbalanced `**`, a lone backtick, `_`
inside an identifier — comes back exactly as written. A mis-parse can cost you a
marker; it can never cost you a character of content.

The ticket's **Runs** tab lists that ticket's `bb_run` entities as **selectable
rows** — the same table the project-wide Runs screen draws, so a run looks
identical in both places — ordered newest-started first by a total comparator
(`started_at` DESC → `drupal_internal__id` DESC → resource id DESC; an unparseable
date sorts last). It costs **no extra request**: the ticket document's `runs`
include already ships each run's full attribute set. No runs ⇒ *"No runs for this
ticket."*

`Enter` (or a click) on a run row opens the **run detail screen**, rendered from
that same sideloaded resource — again no read, so nothing there can fail; opened from
the project Runs, a member's Runs or a runner's Held work it reads the ticket with
its runs itself — with
sections **Run** (`#<id> · <uuid>`, the owning ticket) · **State** (state, phase,
agent, runner) · **Timing** (started, heartbeat, claim expiry, duration) ·
**Footprint** (tokens, tool calls, agent turns, user prompts, prompt words) ·
**Worktree** · **Log** / **Error log** (the `text_long` values, uncapped and
scrollable — a truncated log would be a silent lie; *"No log captured."* when they
never were). Completed runs are read-only; claimed and running runs, and the
ticket's newest failed run, expose `x` to open the cancel confirmation; the Runs
tab's rows only open. `Esc` returns to the screen the run was opened from.

`bakers ui run:<uuid>` opens that run's screen directly, with its ticket's Runs tab
one `Esc` underneath; piped (`| cat`) it prints the same run block, so the target
means one thing whether or not stdout is a terminal.

The project-level **Runs** tab lists the selected project's `bb_run` entities
(`ticket_id.project_id.id`-scoped, `started_at` DESC, **20 rows per page**, moved
with `←`/`→`; BB-292 `LIST_PAGE_SIZE`) in a flat table —
columns **RUN** (`#<id>`) · **TICKET** · **STATE** · **PHASE** (`state_at_start`)
· **AGENT** · **STARTED** (relative age). STATE is derived: an active
(`running`/`claimed`) run whose heartbeat is stale (> 600s) or whose claim lease
has expired shows as `stale`. Empty projects show *"No runs for this project."*;
loading/errors use the shared status-bar pattern.

### How many rows there are (the `N of M ticket(s)` / `N of M run(s)` count)

Both list screens state two quantities side by side: the rows **on screen**, and
the size of the **filtered collection** — every row matching the active criteria
(BB-292 D6c). `20 of 107 ticket(s)` means twenty rows drawn out of a hundred and
seven that match. Neither number replaces the other, so the row count never
silently changes meaning.

The total is the server's own: since BB-305 every `bb_*` collection reports it
as a document-level **`meta.count`** on the page response
(`BbResourceType::includeCount()`), so it arrives **with the rows, in the same
read** (D6e). Three consequences, and they are properties rather than promises:
the total cannot delay the first paint, because there is no second request to
wait for; paging costs exactly one read per page and re-states the total without
re-counting; and a total can never appear beside rows it does not describe,
because the server answered both from one query.

A control plane that reports no total is **not guessed at**. The line then reads
`20 of ? ticket(s)` — the `?` sits in the total's own place, so "this server does
not report a total" is not spelled the same as "counted" (D6d). That is also what
an absent `meta`, a `meta` without a `count`, or a `count` that is not a usable
number renders as. The older `20+` marker is gone with the background walk it
belonged to: it claimed a *lower bound on the collection*, which is a claim about
the rows rather than about the total, and on the last page it was simply false.

While a page is still loading there is nothing on screen but `Loading tickets…`,
so the segment is **omitted** entirely rather than stating a row count that is not
the rows on screen.

> **Historical note.** Before BB-305 the control plane really did emit no total,
> and this number was walked in the background — the list's own query at the
> server's 50-row cap, read sequentially to `links.next`, bounded at 150 reads.
> That cost 3 reads for 105 open tickets, 28 (~9.3 s) for 1340 open runs and 65
> (~36 s) for the closed ones. The walk and its read budget are **deleted**, not
> bypassed.

## Terminal deviations

`bakers ui` places ticket content where the web does: `src/Entity/ticket/placement.ts` mirrors
the ticket page (`core.entity_view_display.bb_ticket.bb_ticket.full`) and the ticket lists
(`views.view.tickets`), and `tests/Entity/ticket/placement.test.ts` fails on any difference
that is not listed here, and on a listed one that no longer exists. One line per difference,
`<region>:<item>`:

- `tabs:runs` — the paged, selectable run table needs the full body height; the Overview's Runs zone keeps the summary and the trail.
- `tabs:addons` — addon tabs are the TUI's extension point; the web has no slot for them.
- `inspector:billing` — the CLI is not served the billing account; reading it would be a new public API.
- `inspector:relations` — links, sub-tickets and referenced tickets have no place on the web inspector; they follow its groups.
- `inspector:status` — closed, frozen, stall, time spent, created, changed and creator are the web page header's; the terminal header has no room for them.
- `reviews:write` — writing a review is a web form; the TUI has none.
- `code:env-vars` — the ticket read does not carry environment variables.
- `code:deployments` — deployments are a separate view the ticket read does not carry.
- `my_work.pager:per-page-choice` — the terminal height decides how many rows fit; a page is 20 rows.
- `project_tickets.pager:per-page-choice` — as on My work.
- `my_work.filters:group` — no terminal picker yet.
- `my_work.filters:has-children` — no terminal picker yet.
- `my_work.filters:label` — no terminal picker yet.
- `my_work.filters:owner` — no terminal picker yet on My work; the project list has `o`.
- `my_work.filters:priority` — no terminal picker yet.
- `my_work.filters:template` — no terminal picker yet.
- `my_work.filters:workflow` — no terminal picker yet.
- `project_tickets.filters:deployment` — no terminal picker yet.
- `project_tickets.filters:has-children` — no terminal picker yet.
- `project_tickets.filters:label` — no terminal picker yet.
- `project_tickets.filters:priority` — no terminal picker yet.
- `project_tickets.filters:workflow` — no terminal picker yet.

## Home-rooted launcher — `runBbUi(opts)`

This package owns the dropsh-tui invocation (BB-194 AC-4). `runBbUi` builds
the dropsh program (renderer + the connection's auth plugins), runs the trivial
`--format tui search bb_project` seed (the renderer discards it and boots
My work). It is **dropsh-decoupled** (dropsh's `buildProgram` is injected, so
this package needs no `dropsh` dependency — AC-5):

```ts
import { runBbUi } from '@bakers-build/addon-bakers-ui';
import { buildProgram } from 'dropsh';

await runBbUi({
  connection,          // { baseUrl, jsonapiPrefix?, authPlugins, configPath? }
  cwd,                 // repo/home root `bakers ui` was started in
  project,             // default project (opaque group), from the registry
  currentUser,         // the connection's user (uuid or name), My work's "me"
  buildProgram,        // dropsh's real buildProgram, injected
  // renderer,         // optional override; defaults to this package's plugin
});
```

The `bakers ui` command is a **thin, home-rooted entry** (AC-1): it resolves the
connection and the `.bakers` dir of the project it was started in — NOT a
project `project.config.js` — and delegates to `runBbUi`; the renderer reads
the default project from the runner record matching that dir. That one composition
point is the only wiring left in the command.

**Which dropsh config it reads** (`connection.configPath` → `$DROPSH_CONFIG`):

1. A user-authored **`.bakers/project.config.js`** wins, if present — a real
   home-level cockpit config (own plugins / scope / project).
2. Otherwise the **shipped fallback** `@bakers-build/conductor/home.dropsh.config.js`
   is used. It carries no connection data: it `import`s `@dropsh/plugin-oauth2`
   by name (resolving from the runner install, not `$HOME`) and reads the
   machine context named by `$BB_MACHINE_CONTEXT` (set by the entry) for
   base_url + credentials. Nothing is generated or written at runtime.

The entry pins **no** read profile, and sets `$DROPSH_AUTH_PROFILE` nowhere
(BB-391). It used to pin one, because a connection declared two profiles
differing only by OAuth scope and the cockpit's owner-gated
`bb_conductor`/`bb_run` reads came back empty under the wrong one. BB-359
moved capability onto the OG rank an identity holds in its workspace, so both
resolved to the same role; a v3 connection declares ONE provider marked
`default: true` and there is nothing to choose between. dropsh stays unmodified —
only its public `buildProgram` + config seam are used (AC-5).

## Testing

Vitest covers the pure modules (liveness/status derivation, the dropsh reads, the
`ListTable` configurations and the ticket/run render blocks)
and, under `tests/Kernel/`, boots the **real** `runTicketTui` over a fake TTY pair
at 120×40 — emitting real keystrokes and real SGR mouse reports and asserting on
the real rendered transcript, including the row geometry at several widths against
an independent width oracle. Run it from the monorepo root:

```bash
cd bakers-cli && npx vitest run addons/bakers-ui/tests
```

`pnpm --filter @bakers-build/addon-bakers-ui test` runs the same suite (BB-309). It
did **not** until then: the package declared no `test` script, so a filtered run
selected nothing, printed nothing and exited 0 — every gate ever stated in that
form for this addon had been passing by running no tests at all. Judge either
form by its **exit code**; `--reporter=basic` no longer exists in vitest 4, so a
grep verdict goes silently blind.

The click/scroll walk over a real emulator is
spec-designated **manual acceptance** (a terminal, not a browser, so no
Playwright-BDD; same as BB-175).
