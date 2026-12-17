# App screens: design proposals in Figma (handover)

- **Status:** 2026-12-16. The ticket overview and ticket detail v3 have since been built on `next`; the sections about them describe the state of 2026-12-05. In progress: time tracking, budget control and billing, see [Budgets and billing accounts](#budgets-and-billing-accounts-2026-12-16) and [Reviewing a time proposal](#reviewing-a-time-proposal-2026-12-17). Those proposals exist only in Figma.
- **Figma:** file `sr31HfHNWbCeNsxvXbt4wv`, page "Screens · Core" (`21:5`).
- **Goal:** keep the current app state in Figma and propose improvements for the central screens there, before anything changes in Designbook or the repository.

## Where things are in Figma

| What | Node | Notes |
|---|---|---|
| Current app state, 12 captured screens | page "📦 Archiv", section `1061:14647` | Captured 2026-12-04 from a local DDEV install of `next` with the `recipe-test` seed. Raw editable frames, not library instances. Archived 2026-12-05. |
| Old "Ist" screens from October | page "Archiv", section `1060:8508` | Archived, GAIA look. |
| Ticket detail v2 (by CW), 13 frames | page "📦 Archiv", section `1182:3523` | Archived 2026-12-05 with its status pills; replaced by v3. Every v2 frame has a v3 counterpart. |
| Proposal: ticket overview | section `1079:3337` | "Vorher" `1079:3338` is a clone of the captured screen; "Nachher" `1079:3969` is the proposal. Note `1079:4832`, legend `1104:3428`. |
| Proposal: ticket detail v3 | section `1091:3339` | Overview `1091:3343`, Comments `1092:3347`, Runs `1092:3721`, Activity `1092:4164`, Editing `1155:3357`, More menu `1155:3742`. Note `1091:3340`. |
| Ticket detail v3: In review, Closed | frames `1172:3437`, `1172:3943` in section `1091:3339` | Whole pages with the "Review to decide" card and the "Result" block. Static inspector. |
| Ticket detail v3: Run failed, Frozen, Frozen + run failed, Add-ons dialog | frames `1178:3437`, `1178:3935`, `1178:4426`, `1178:4930` | Whole pages, static inspector. |
| Interactive inspector fields | frame `1166:3363` | Ten component sets with click actions; instances in the Overview frame. |
| Ticket detail v3 states | frame `1143:3353` in section `1091:3339` | Header and Properties in nine states: run running, needs action (failed, stalled, runner offline), Frozen, Blocked, Unassigned, Done, Cancelled. |
| Proposal: budgets and billing account | section `1247:892` | Budgets `1247:893`, account with milestones `1248:892`, account over budget `1248:1517`, edit dialog `1248:2126`, note `1248:2240`. |
| Proposal: reviewing a time proposal | section `1257:8612` | Week with open proposal `1257:8613`, proposed entry panel `1261:892`, after saving `1261:1415`, discard dialog `1261:1885`, note `1261:2360`. |
| Pagination states | frame `1139:3378` in section `1079:3337` | First, middle and last page, few pages, open page-size menu. |
| Run pulse component | set `1083:3343` (variants `1083:3337`, `1083:3340`) | Two variants with a looping smart-animate. Playback in presentation mode was not checked. |

Status pills ("Status · UMGESETZT / TEILWEISE / OFFEN / ERSETZT / NICHT GEPRÜFT") sit above the older proposal frames on "Vorschläge & Konzepte" and "Statistiken · #56".

## Decisions by the owner (2026-12-04)

These apply to the Figma proposals. None of them has been applied to code, CLI or docs.

1. **Type and spacing.** Type was too small and everything too tight. The proposals use a ticket title of 16 px, body text of 14–15 px and meta text of 13 px, rows of about 76 px and a 32 px content margin.
2. **Creator is not prominent.** The creator appears only in the grey meta line: `BB-142 · created 5 days ago by <name>`, following GitHub and GitLab. No creator avatar.
3. **Filters sit above the table,** as one row (scope, Phase, Assignee, Priority, Labels, More filters), not in a left column.
4. **No "Waits for you" marker.** No badge and no accent bar. `docs/decisions/app-appearance.md` still reserves butter for that meaning; whether that document changes is open.
5. **"Runner" instead of "Conductor"** as a label. The label stays **"State"**: a short-lived rename to "Phase" was reverted on 2026-12-04, because the field is `state` and `phase` already groups the states in `bb_core.workflows.yml` (prepare, running, review, done, cancelled).
6. **States have no colour of their own.** Every state chip is neutral and carries a progress ring: Qualification dashed, Plan a quarter, Working half, Review three quarters, Done full with a check. Cancelled is a muted filled circle with an X. `cancelled` is a terminal side-exit of the `bb_work` workflow, reachable from every open state.
7. **Two glyphs in front of the ticket, at most one per row** (none for Done and Cancelled): a pulsing green dot while a run is claimed or running (nothing to do), and a red dot when someone has to act. The reason for red stands in red behind the runner name: "stalled 8 h" (the live run has not changed for over 6 hours, `TicketHealth::STALL_AFTER`; row BB-145), "failed" (the last run failed or expired, also a ticket parked by the failed-run breaker; row BB-146), "offline" or "no access" (the runner; row BB-105). No glyph when no run is active and nothing is wrong; a hollow circle for "no run" and an orange dot for a stalled run were tried and dropped. Frozen and blocked are not run statuses: they show as outlined chips "Frozen" (with a monochrome snowflake, row BB-110; the blue ice shard was dropped) and "Blocked" (row BB-100) next to the state chip. The State column is 220 px and the Assignee · Runner column 250 px wide for that.
8. **Status colours are strong:** green `#1FA94B` and red `#E5383B`. These are fixed values, not CI tokens yet. Ice blue (`#7DD3FC` / `#1E9BF0`) is no longer used in the ticket overview since the frozen glyph became monochrome.
9. **Assignee and runner share one column,** the person above the runner. "No runner" is grey text, not a red badge.
10. **No Runs column** in the ticket overview.
11. **Assignee avatars are AI-generated portraits:** playful, and without app colours (no rose, lime, butter, crust orange or red). The people in the mockups are fictional (Maya Lindqvist, Jonas Weber).
12. **Ticket detail keeps the structure of v2** (header, four tabs, right column with links and properties) and gets the CI look, the larger type scale and a Runs tab as a table.
13. **Quiet pagination** below the ticket table: range on the left ("1–20 of 248"), page numbers in the middle without borders, the current page on a soft fill, previous and next as bare chevrons and gaps as "…", and "20 per page" on the right as a text select with 20, 50 or 100. A first version with bordered GitLab-style buttons was replaced as too heavy. The states (first, middle, last page, few pages, open page-size menu) sit in the frame "Pagination · Zustände (Vorschlag)" in the overview section. In Drupal this is the View's full pager with "Expose items per page".
14. **Unassigned** shows a dashed empty avatar with a person glyph and grey "Unassigned" (row BB-150).
15. **Ticket detail v3 speaks the overview's language.** Header: the same green or red glyph before the key, Frozen and Blocked chips next to the state chip, no glyph for Done and Cancelled. Properties: the red reason behind the runner name, "Unassigned" and "No runner" in grey. Runs tab: Running green, Failed and Expired red, Done and Cancelled neutral with check and X; "Step" names the ticket state the run started in (`state_at_start`). The red failure banner on the Overview tab shows only while the failed run is the latest. Activity names the app's states (Qualification, Plan, Working, Review), not "spec" or "coding".
16. **The pager appears only when a list has more than one page.** The v3 Runs tab with five runs shows none.
17. **Reading width.** The sections of the ticket detail Overview tab (Description, Acceptance criteria, Runs, Documents) are at most 680 px wide, about 75 characters per line instead of about 113.
18. **The state chip leads the ticket detail header:** 14 px semibold with a 16 px ring, 28 px high (32 px with 15 px type was tried and felt too big); the Frozen and Blocked chips next to it have the same height.
19. **Less beige on beige.** A filled beige pill now means a state only. Label, reviewer and agent chips are outlined. Table headers (ticket table, run table) have no fill and a bottom rule. In the sidebar the current page ("Tickets") is a light card with a border and its parent ("Projects") has no fill.
20. **Assignee and reviewer look alike in the ticket detail Properties:** a 20 px avatar, the name and a chevron, because both are picked from people. The reviewer is no longer a chip. Unassigned shows the dashed empty avatar. Several reviewers stand below each other with one chevron on the first line; a person without a photo gets an initials avatar (card "Mehrere Reviewer", `1147:3355`).
21. **The v3 inspector carries the app's fields** (checked against a live ticket on app.bakers.build and `TicketInspectorRows`), in four parts: Links; Properties (Assignee, Reviewers, Runner, Priority, Type, Recipe, Labels, Estimate, Spent); Relations (Parent, Blocked by, Origin); and three collapsed rows (Related with sub-tickets and referenced tickets, Code, Billing). Not carried over as rows: Stall (the reason stands in red behind the runner and as the red glyph in the header), Created by (header meta line) and Runs (Runs tab).
22. **The ticket detail header follows GitLab's work item header:** a breadcrumb line with project, "Tickets" and the key; the title; then one meta line with the state chip, the Frozen or Blocked chip, the run status, the type and "created 5 days ago by **name**" with the name in bold. The run status is spelled out there, glyph plus words ("Run running · 12 min", in red "Run failed", "Run stalled 8 h", "Runner offline"), instead of a bare dot before the key; without a run it is absent.
23. **"Edit" and a more button replace "Actions"** in the ticket detail header. "Edit" makes title, description and acceptance criteria editable in place (frame `1155:3357`), following GitLab's work item edit mode: the "Edit" button disappears and only the more button stays in the breadcrumb line; the large title becomes a labelled field "Title (required)" with a single-line input in body type (15 px); the meta line with state chip and run status and the tab band are hidden; Description and Acceptance criteria become editors with a toolbar and a "Switch to plain text editing" footer; "Save changes" (dark) and "Cancel" sit at the bottom left under the last editor, not in the header. Runs, Documents and the inspector stay visible, as GitLab keeps the rest of the page. A first version with the buttons in the header, the large title in a box and Runs and Documents hidden was replaced. The more button (…) opens the other functions: Cancel run, Freeze ticket, Add-ons, Copy link and, set apart in red, Cancel ticket (frame `1155:3742`). The properties in the inspector stay editable without "Edit".
24. **One affordance per field type in the inspector** (types checked against `BbTicket`). Single choice (Assignee, Runner, Priority, Type, Recipe, Parent) keeps the chevron. Multiple choice (Reviewers, Labels, Blocked by) has no chevron and a small "+" after the last value. Entry (Estimate) has no chevron; the value turns into an input on click. Read-only (Spent, Origin) has no control and regular weight; editable values are medium weight. Empty values are grey ("Unassigned", "No runner", "None"). Priority shows the word ("Medium"), not the app's "P2".
25. **Properties are grouped by a little space, without sub-headings:** Assignee, Reviewers; Type, Priority, Labels; Runner, Recipe; Estimate, Spent. Runner and Recipe stand together because both describe the execution.
26. **Related, Code and Billing are drawn open in the Overview frame** (`1091:3343`) so their content is visible; the other frames show them collapsed with a summary. Related lists sub-tickets and referenced tickets as key, title and state; Code shows Branch, Base branch, Environments and Env vars; Billing shows Billing and Source. The values are mock data: how the app renders Env vars and whether Billing is editable was not checked.
27. **Inspector typography has three sizes and one role per style.** Section heading 15 px semibold, the same for all six parts; field label 14 px regular in grey; value 14 px medium whether editable or not (the control shows editability, not the weight); additional info (state in ticket rows, sub-headings, summaries of collapsed parts) 13 px regular in grey; mono only for technical identifiers (runner, branch, ticket key in lists), always 13 px; underline only for what leaves the app (Links, Origin, Environments). This replaces the weight rule of decision 24.
28. **Links stand below Properties,** not at the top of the inspector: Properties, Links, Relations, then Related, Code, Billing. The owner was unsure about the top position; this order is a proposal.
29. **Editing the inspector fields is a clickable prototype.** Frame "Inspector · Felder (interaktive Komponenten)" (`1166:3363`, in section `1091:3339`) holds ten component sets with click actions; the Overview frame `1091:3343` uses their instances and is the flow start "Ticket detail v3 · Felder bearbeiten". Single choice (Assignee, Type, Priority, Runner, Recipe, Parent): a click opens a menu, the current entry carries a check, choosing an entry closes the menu and sets the value; "Unassigned", "No runner" and "None" are entries that clear the field. Multiple choice (Reviewers, Labels, Blocked by): the menu stays open, a click toggles an entry, a click on the field closes it; while open, label chips carry an "x" that removes the label. Estimate: a click turns the value into an input with the hint "e.g. 4h, 30m". People, label and ticket menus have a search line (not functional). Every change is meant to save at once, without a button.
30. **"In review" and "Closed" exist as whole v3 frames,** taken over from v2 (`1172:3437`, `1172:3943`, right of the More menu frame). In review: the header shows the Review chip and "1 review awaiting acceptance" in neutral ink, not red; a bordered card "Review to decide" stands first in the main column with the reviewer, a "submitted" chip, the time, the review text, "Accept" (dark), "Reject" and the link "Open review"; the run strip ends with "Review · done". Closed: the header shows the Done chip and "closed yesterday" at the end of the meta line; a "Result" block stands first with four tiles (Runs, AI usage, Time against the estimate, Rating) and the line "Delivered with MR !88 · deployed to prod with BB-150"; the Runs section is dropped as in v2; the inspector carries no controls.
31. **The remaining v2 parts are carried into v3** (2026-12-04). New frames: Run failed (`1178:3437`), Frozen (`1178:3935`), Frozen + run failed (`1178:4426`) and the Add-ons dialog (`1178:4930`). Run failed: red "Run failed" in the meta line, the run strip ends with "Working · failed", a "Restart run" button right of the Runs heading, and below the strip a light red banner with the failed step, the full error message and "Open run". Frozen: the Frozen chip, "20 min ago" and the link "Unfreeze" in the meta line, no run status. Add-ons dialog: tabs Ports and Tailscale, "Open port", "Close ports", the last request and its address. Editing: the hint "Ctrl+Enter saves · Esc cancels" next to the buttons, and three save states in the inspector (saving spinner, saved check, and a red conflict note "Someone changed this meanwhile. The page shows their value."). More menu: "Write review" first and "More settings" before "Copy link". Every ticket detail frame carries "Auto-refresh on · updated 4 s ago" in the footer, as plain grey text without the green dot of v2, because green means a running run.
32. **The section is laid out in four labelled rows** (Tabs; Zustände und Modi; Kopf und Properties je Zustand; Interaktive Feld-Komponenten) and **the prototype starts at the ticket overview** (flow "Tickets · Übersicht und Detail" on `1079:3969`). Left and right arrow keys step through the ticket overview and all twelve ticket detail frames. Clicks: row BB-142 opens the ticket; "Edit" opens Editing, "Cancel" and "Save changes" return; the more button opens the More menu, "Add-ons" there opens the dialog, its close icon returns.
33. **Consistency pass (2026-12-05).** The left sidebar is the same in the ticket overview proposal and all ticket detail frames: the team is "Runner Owner Crew" (was "Conductor Owner Crew", following decision 5) and the user at the bottom shows the portrait instead of the initial "N". Agents in the Comments tab are named after the app's states ("Working agent", "Plan agent"). The state cards follow the inspector rules. The note in the v3 section was rewritten to the current state.

## Implementation of v3 (assigned to CW)

The owner decided on 2026-12-05 that CW implements ticket detail v3. The Figma section `1091:3339` is the reference; the decisions above give the reasons. Designbook owns the theme artifacts (see `docs/bakers/conventions.md`).

Frames, in the section's rows:

| Row | Frames |
|---|---|
| Tabs | Overview `1091:3343`, Comments `1092:3347`, Runs `1092:3721`, Activity `1092:4164` |
| States and modes | Editing `1155:3357`, More menu `1155:3742`, In review `1172:3437`, Closed `1172:3943`, Run failed `1178:3437`, Frozen `1178:3935`, Frozen + run failed `1178:4426`, Add-ons dialog `1178:4930` |
| Header and Properties per state | board `1143:3353` |
| Interactive field components | frame `1166:3363` |

What is a decision and what is mock data:

- Decisions: structure, header, status language, inspector order and controls, typography, edit mode, reading width (decisions 12 and 15 to 31).
- Mock data: people, ticket keys, run times, token counts, the contents of Related, Code and Billing, and the Result tiles. How the app renders Env vars and whether Billing is editable was not checked.
- Not checked against code: whether "Write review", "More settings", the rating and "Delivered with" exist in `next` as v2 assumed; they were taken over from v2.
- Differences from the app today that need a decision before coding: "Runner" instead of "Conductor" (decision 5, open whether app, CLI and docs follow), Priority as a word instead of "P2" (decision 24), the status colours as fixed values instead of tokens (decision 8).

## Budgets and billing accounts (2026-12-16)

Goal: bakers.build covers time tracking, budget control and billing to the extent Harvest does, and a billing sheet hands the billing on to Lexware. Harvest is the reference: compare every one of these screens with its Harvest counterpart.

Agreed with the owner:

1. **A billing account is the counterpart of a Harvest project.** Budget control happens per account.
2. **No billing profile in these screens.** The account already holds budget, rate and fixed fee. `billing_profile` on group and workspace is an untyped map, and no feature that reads it was found.
3. **Work packages can be milestones of one fixed-fee account** instead of one account each. Harvest does the same with "Milestone payments".
4. **Order:** budgets and account detail first, then time tracking, then the billing sheet with the Lexware handover.

Proposed in the frames, not confirmed yet:

- "Budgets" is a tab under Insights: all accounts grouped by customer (the bakers.build group) with budget, recorded, remaining and ready to bill.
- Use of a budget is the recorded time, not the billed time.
- The budget of a milestone account is the sum of all milestones. Harvest counts only the fees due so far.
- Every ticket belongs to a milestone, so the use per work package is visible. Harvest does not show that within one project.
- Red marks only an exceeded budget or milestone.
- Customers, people and amounts are mock data.

Missing in `next` (checked 2026-12-16):

- `bb_track_account` has one `fixed_fee`; there are no milestones, no monthly fee and no link from a ticket to a milestone. Every sheet of a fixed-fee account carries the full fee.
- `BillingSheets::budget()` counts billed sheets only, so an exceeded budget shows only after billing.
- The billing report shows hours without amounts or budgets. There is no Lexware integration.

Open:

- **When a milestone becomes billable:** by its date alone, as in Harvest and in the frames, or also after a manual release. Recommended: the release, so that no work package is billed before the customer has accepted it.
- Time tracking: the week view names only group and project, while Harvest also shows the task and marks today. The review of a time proposal is drawn, see [Reviewing a time proposal](#reviewing-a-time-proposal-2026-12-17).
- Lexware: which data the handover needs and where the customer's invoice data lives.
- `time-tracking-and-billing.md` names Harvest as the external billing system and has to follow once this is decided.

## Reviewing a time proposal (2026-12-17)

`bb-prepare-time` stores a Submission in state `proposed`; its entries are reviewed on the week sheet `/<group>/time?submission=<uuid>` (`WorklogWeekForm`). Today that page marks them only with the cell hint "Proposed" and a faint row "Proposed — not yet recorded"; a second review page `/time/submission/<uuid>` (`SubmissionReviewForm`) carries "Save time" and "Discard proposal".

Proposed in the frames, not confirmed yet:

- A card above the week says a proposal is open (entries, date range, hours, when it was prepared, "Not booked") and holds "Discard proposal".
- Proposed cells have a dashed border, recorded cells a solid one. No colour of their own, no butter.
- Day headers show the day's sum against the schedule ("6:15 of 8:00"); today carries a dot, as in Harvest. Rows name the ticket title, the key in mono, project and customer.
- A click on a cell opens a side panel (duration, description, project, ticket, billing account, source) instead of a dialog, so the week stays visible.
- "Save time" at the bottom saves the week including the proposal; "Submit week" follows as a separate step. Discarding asks once.

Mock data: people, customers, tickets, times, the description. Not checked against code: "Remove entry" for a proposed entry, the discard confirmation (the code discards at once), the schedule per day in the header, showing `source_system` and `source_key` in the panel.

Open: whether `/time/submission/<uuid>` goes away and prepare-time links to the week directly; a proposal spanning two weeks; the error state of a cell.

## Findings worth keeping

- Production (`app.bakers.build`) is older than `next`. Production still shows the old list row with the creator's avatar and name; `next` already renders a table with a small "by …".
- The captured ticket detail page is 2102 px wide at a 1440 px viewport because the links band overflows. Moving the links into the right column, as v2 and v3 do, removes that.
- The app colours the current state only in the state-flow bar of the ticket detail (`components/state-flow/state-flow.twig`): plan and claimed use the lease colour, working, running and done the running colour, and only review has a filled chip (rose).
- Upsun Dispatch was named as a reference. Its public pages show no screenshot of a list or run view, so nothing visual was taken from it.

## Open

- Ticket detail v3: all v2 frames have a v3 counterpart. Not drawn: the other more-menu variants (Retry run, Unfreeze, state transitions) and the Tailscale tab of the Add-ons dialog.
- Ticket overview: the "Ticket" column header sits 4 px left of the titles; the tab band has a gap after "Runners".
- The state cards on the board `1143:3353` show a short Properties block without Type and Recipe; typography, controls and order follow decisions 24, 25 and 27.
- Inspector editing: the prototype closes a menu only by a click on the field, not by a click outside; chips show the "x" only while the menu is open (a hover "x" is not drawn); adding and removing Links, the view without write access, and the other tabs' inspectors (still static rows) are open.
- Whether the green and red values become status tokens, and whether butter gets a new meaning.
- Whether "Runner" is also renamed in the app, CLI and docs.
- Further central screens after the ticket overview and ticket detail: My work, project overview, board.
- Older open proposals: members table, runs with reason and actions, My work filter column, mobile.

## Working notes for the next session

- Never change existing Figma screens, variables, text styles or library components without being asked. Proposals go into their own section; "Vorher" frames are clones.
- The proposals bind colours to the variable collection "BB · Vorschlag CI" where a token exists.
- To capture an authenticated local page into Figma: load the Figma capture script in the browser session, call `captureForDesign` without awaiting it, wait for the submit response, then poll the capture. Pass the node id of a section so the capture lands there.
- Figma's image generation places a temporary frame on the first page ("Strategy & Branding"); copy the image hash and delete the frame. Each generation uses Figma AI credits.
- Local setup for a fresh capture: DDEV with the `recipe-test` seed, see `docs/bakers/testing.md`.
