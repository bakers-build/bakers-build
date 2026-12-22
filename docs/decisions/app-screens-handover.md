# App screens: design proposals in Figma (handover)

- **Status:** 2026-12-16. The ticket overview and ticket detail v3 have since been built on `next`; the sections about them describe the state of 2026-12-05. In progress: time tracking, budget control and billing, see [Budgets and billing accounts](#budgets-and-billing-accounts-2026-12-16) and [Reviewing a time proposal](#reviewing-a-time-proposal-2026-12-17). Those proposals exist only in Figma.
- **Figma:** file `sr31HfHNWbCeNsxvXbt4wv`, page "Screens · Tickets" (`21:5`, formerly "Screens · Core") for the ticket overview and ticket detail v3, and page "Screens · Time, Insights, Billing" (`1309:426`) for My time (time proposal), Project › Billing and Insights. The move gave the latter new node ids; this document uses the new ones. The superseded billing proposal of 2026-12-16 is on the archive page.
- **Goal:** keep the current app state in Figma and propose improvements for the central screens there, before anything changes in Designbook or the repository.

## Where things are in Figma

| What | Node | Notes |
|---|---|---|
| Current app state, 12 captured screens | page "📦 Archiv", section `1061:14647` | Captured 2026-12-04 from a local DDEV install of `next` with the `recipe-test` seed. Raw editable frames, not library instances. Archived 2026-12-05. |
| Old "Ist" screens from October | page "Archiv", section `1060:8508` | Archived, GAIA look. |
| Ticket detail v2 (by CW), 13 frames | page "📦 Archiv", section `1182:3523` | Archived 2026-12-05 with its status pills; replaced by v3. Every v2 frame has a v3 counterpart. |
| Proposal: ticket overview | section `1079:3337` | "Vorher" `1079:3338` is a clone of the captured screen; "Nachher" `1079:3969` is the proposal. Note `1079:4832`, legend `1104:3428`. |
| My time: week without per-day actions, and variant A (per-day actions as a row) | page "📦 Archiv", section `1292:8508` | Archived 2026-12-17: `1257:8613`, variant A week `1291:1212` and day saved `1291:1745`. Replaced by variant B `1309:3646`. |
| Proposal: ticket detail v3 | section `1091:3339` | Overview `1091:3343`, Comments `1092:3347`, Runs `1092:3721`, Activity `1092:4164`, Editing `1155:3357`, More menu `1155:3742`. Note `1091:3340`. |
| Ticket detail v3: In review, Closed | frames `1172:3437`, `1172:3943` in section `1091:3339` | Whole pages with the "Review to decide" card and the "Result" block. Static inspector. |
| Ticket detail v3: Run failed, Frozen, Frozen + run failed, Add-ons dialog | frames `1178:3437`, `1178:3935`, `1178:4426`, `1178:4930` | Whole pages, static inspector. |
| Interactive inspector fields | frame `1166:3363` | Ten component sets with click actions; instances in the Overview frame. |
| Ticket detail v3 states | frame `1143:3353` in section `1091:3339` | Header and Properties in nine states: run running, needs action (failed, stalled, runner offline), Frozen, Blocked, Unassigned, Done, Cancelled. |
| Superseded: budgets and billing account | page "📦 Archiv", section `1247:892` | Archived and replaced on 2026-12-17 by the Project › Billing and Insights sections. Budgets `1247:893`, account with milestones `1248:892`, account over budget `1248:1517`, edit dialog `1248:2126`, note `1248:2240`. |
| Proposal: billing account variants | section `1309:6304` | Account pages: Time & materials `1309:6305`, Fixed fee single `1309:6834`, milestones `1309:7305`, monthly `1309:7917`, Non-billable `1309:8442`; their edit dialogs `1309:6792`, `1309:7262`, `1309:7803`, `1309:8394`, `1309:8866`; project Billing tab with several accounts `1309:8902`, in three labelled rows (list, account page per variant, edit dialog per variant). |
| Proposal: Insights | section `1309:9240` | Billing report `1309:10233`, Billing sheets `1309:10705`, billing sheet detail (draft) `1309:11077`; Budgets v2 `1309:9825`; Overview `1309:9241`: the content of "1 · Workspace › Insights › Overview" (`84:13`, page "Statistiken · #56", built in the app) in the shell of Budgets v2, with the tabs Overview, Budgets, Billing report, Billing sheets. Colours mapped to the CI: "new" crust `#A9492B`, "done" green `#4F8A3A`, as in the live app; table headers without fill. Mock data (projects, people, Oct 2026) taken over unchanged. |
| Proposal: reviewing a time proposal | section `1309:427` | Week with open proposal and per-day actions `1309:3646`, proposed entry modal `1309:428`, after saving `1309:1012`, discard dialog `1309:1472`, note `1309:2002`, proposal spanning two weeks `1309:2007`, week not saved `1309:2530`, invalid cell in the modal `1309:3061`, one day saved `1309:4166`, one day discarded with undo `1309:4681`, several entries in one cell `1309:5196`, their modal `1309:5720`. |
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
5. **A milestone becomes billable only after a release** (owner, 2026-12-17), not by its date as in Harvest, so that no work package is billed before the customer has accepted it. The date is a plan. The frames of 2026-12-16 still show "Billable from"; the variants below replace them.
6. **The account variants follow Harvest:** Time & materials, Fixed fee with a single fee, milestones or a monthly fee, and Non-billable. HubbS maintenance is an example of a fixed fee with a monthly payment.
7. **The project's account list shows each account's type** at a glance.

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

- Time tracking: the week view names only group and project, while Harvest also shows the task and marks today. The review of a time proposal is drawn, see [Reviewing a time proposal](#reviewing-a-time-proposal-2026-12-17).
- Lexware: which data the handover needs and where the customer's invoice data lives.
- `time-tracking-and-billing.md` names Harvest as the external billing system and has to follow once this is decided.

## Billing account variants (2026-12-17)

Section `1309:6304` holds one account page and one edit dialog per variant, and the project Billing tab with several accounts. Harvest's Fixed Fee project has the same three fee options (single fee, monthly, milestone schedule). Proposed in the frames, not confirmed yet:

- **Time & materials** (`1309:6305`, the page of 2026-12-16): billed at the hourly rate; budget none, hours or amount, optionally reset every month.
- **Fixed fee, single fee** (`1309:6834`): one row "Project fee" with a planned date and a "Release" button. Released, the whole fee is ready to bill. The hourly rate is internal and only measures use against the fee. Assumed: the release applies to the single fee as to milestones.
- **Fixed fee, milestones** (`1309:7305`): column "Planned" in place of "Billable from"; status Planned, "Release" (button), "Released 14 Dec", "Billed · <sheet>". Ready to bill is the sum of released milestones.
- **Fixed fee, monthly** (`1309:7917`, HubbS – Wartung): fee per month and a first and last month; each month is ready to bill once it has ended, without a release. The fee is the month's budget; a month over it is red, the bill stays the fee. Assumed: no release for months.
- **Non-billable** (`1309:8442`): budget in hours only, no rate, no Billing block, no "Create billing sheet" and no Billing sheets tab.
- **Edit dialogs:** Type (Time & materials, Fixed fee, Non-billable); for a fixed fee the choice Single, Milestones, Monthly; otherwise the choice of budget. Fields follow the variant.
- **Project Billing tab** (`1309:8902`, today `/<workspace>/project/<uuid>/accounts`, which lists only name, a sub line and "Default"): one row per account with name, type and its kind (Hourly rate, Monthly, Milestones, Single fee, Hours budget), terms, recorded and budget left; the default carries the "Default" chip. Five accounts of one project as the example.

- **Insights › Budgets v2** (`1309:9825`, clone of `1247:893`): the sub line of every account names type and kind ("Fixed fee · Milestones · 5", "Fixed fee · Monthly · €4,500/month", "Non-billable · hours only"); LOK and HubbS – Wartung carry the figures of their variant pages; a single fee not yet released shows "Not released" in Ready to bill.

- **Billing account detail page** (all five account pages): the live app has no such page, only "Edit" in the project's Billing tab. It is reached from a row of the project's billing account list (each row ends in an arrow) or from an account in Insights › Budgets. The breadcrumb ends in "Billing accounts"; under the name follow only the variant pill and the dates.
- **The variant is an outlined pill** ("Time & materials", "Fixed fee · Single", "Fixed fee · Milestones", "Fixed fee · Monthly", "Non-billable") in the account list, in the header of the detail page and under every account in Insights › Budgets v2. Outlined, because a filled pill means a state (decision 19).
- **Sidebar project icons** are the live ones: "Bakers Platform" carries the icon of the project bakers, "lok" its own; projects without an icon show a letter avatar.

- **Insights › Billing report** (`1309:10233`): built on the live tab and the proposal "2 · Workspace › Insights › Billing report" (`86:318`, page "Statistiken · #56"); live capture "Ist · Insights › Billing report" `1071:2551` on the archive page. By account or by person; summary Hours, Open, On draft sheets, Non-billable instead of the live cards with field names; every account carries its variant pill; a missing external ID is red; still no prices.
- **Insights › Billing sheets** (`1309:10705`): no earlier screen existed. State filter (All, Draft, Billed, Voided), Account, Year; summary Draft, Billed this year, Ready to bill; columns as live (Number `BS-<year>-<sequence>`, State, Account, Period, Hours, Amount, Reference). A voided sheet is muted and struck through.
- **Billing sheet detail** (`1309:11077`, draft): breadcrumb Insights › Billing sheets, the state, "Bill" and "Void", summary, tickets with hours and amount, and the properties the live detail shows (account, external ID, project, period, rate, reference, note, created, billed).

Missing in `next` for these: monthly fee with first and last month, milestones, a release with its state, and the hours budget shown without amounts. Harvest's per-person and per-task rates and budgets are not proposed.

## Reviewing a time proposal (2026-12-17)

`bb-prepare-time` stores a Submission in state `proposed`; its entries are reviewed on the week sheet `/<group>/time?submission=<uuid>` (`WorklogWeekForm`). Today that page marks them only with the cell hint "Proposed" and a faint row "Proposed — not yet recorded"; a second review page `/time/submission/<uuid>` (`SubmissionReviewForm`) carries "Save time" and "Discard proposal".

Proposed in the frames, not confirmed yet:

- A card above the week says a proposal is open (entries, date range, hours, when it was prepared, "Not booked") and holds "Discard proposal".
- Proposed cells have a dashed border, recorded cells a solid one. No colour of their own, no butter.
- Day headers show the day's sum against the schedule ("6:15 of 8:00"); today carries a dot, as in Harvest. Rows name the ticket title, the key in mono, project and customer.
- **A click on a cell opens a modal, not a side panel** (owner, 2026-12-22): the app's dialog hull (`bb_theme:dialog`), 720 px wide and centred, with title and close button in the head, the fields (duration, description, project, ticket, billing account, non-billable, source) in the body and "Cancel" and "Apply" at the bottom right; "Remove entry" stands at the bottom left. The side panel of 2026-12-17 is replaced in all three frames.
- "Save time" at the bottom saves the week including the proposal; "Submit week" follows as a separate step. Discarding asks once.

Mock data: people, customers, tickets, times, the description.

Checked against `next` (2026-12-17, `bb_track`):

- **Remove entry:** neither page has an action for one proposed entry. On the week sheet, clearing a proposed cell deletes that entry when the week is saved (`WeekSheet::planCell`, guarded by delete access). `SubmissionReviewForm` can only save or discard the whole proposal. "Remove entry" in the modal would therefore clear the cell; it needs no new backend.
- **Discard confirmation:** none. "Discard proposal" is a danger submit button that discards at once (`SubmissionReviewForm::discard`). The confirmation in the frames would be new.
- **Schedule per day:** exists. Every user has a weekday schedule (`work_schedule`, edited in `WorkScheduleForm`, `day_0` to `day_6`), which the team time status tool already reads. The week sheet does not show it yet, so "6:15 of 8:00" needs only rendering.
- **Source in the modal:** `source_system` and `source_key` are not stored as fields. `source_keys` holds only a hash; the original input including both values sits in the JSON field `source_data`. The modal can show them from there.

Answered by the code:

- **A proposal spanning two weeks already works.** The week sheet shows the proposal's entries of the shown week only. Saving books those; the Submission stays `proposed` until its last entry is booked and then becomes `draft` (`WeekSheet::closeBookedProposal`). The frames lack the hint that more entries wait in another week: the proposal card should say so and link that week.
- **Cell errors exist.** Saving is all or nothing: on any error nothing is written, the page says "The week was not saved. Correct the marked cells; nothing was changed." and marks the cells. Cell messages: an invalid duration (`WorkTimeRules::durationError`), "This day already has several entries. Edit them one by one.", "This entry changed. Reload the week." and "This entry can no longer be changed." The frames lack this state.

Open:

- **Whether `/time/submission/<uuid>` goes away.** `bb-prepare-time` hands out `/time/submission/{uuid}` (its `SKILL.md`), which is also the Submission's canonical link. Recommended: keep the URL as the stable link and let it redirect to the week sheet with `?submission=<uuid>` at the week of the earliest open entry, then drop `SubmissionReviewForm`. Skill, eval fixtures and links stay valid.
Drawn on 2026-12-17, not confirmed yet:

- **Proposal spanning two weeks** (`1309:2007`): the card counts the whole proposal ("10 entries · Thu 10 – Wed 16 Dec · 25:00 h") and adds one line: "7 of them are in this week. 3 entries (6:30 h) are in 7 – 13 Dec and stay proposed until you save that week." with the link "Open 7 – 13 Dec →". The text above "Save time" names only this week's entries.
- **Week not saved** (`1309:2530`): a light red banner above the proposal card carries the app's message and the number of marked cells. A marked cell has a solid red 2 px border in place of the dashed or solid one; below its row a red line names the day and the cell's message, e.g. the duration error and "This entry changed. Reload the week.". Red is the fixed `#E5383B` of decision 8.
- **Invalid cell in the modal** (`1309:3061`): the duration field has the red border and the duration error below it; the cell in the week stays marked.
- **Save or discard per day** (user request and decision 2026-12-17; frames `1309:3646`, `1309:4166`, `1309:4681`): below the day's sum ("6:15 of 8:00") stand "4:45 proposed", a dark "Save" button and a secondary "Discard" button, 32 px high and as wide as the cells; header cells align to the top. Saving a day saves every cell of that day, proposed entries and own changes alike, the same rule as the week. The bottom button is "Save week"; "Discard proposal" in the card stays for the whole proposal. The card legend reads "Proposed — save or discard each day above its column". Every My time frame with open proposals carries the header actions.
- **One day saved** (`1309:4166`): the day's cells turn solid, its proposed sum becomes "—", "Recorded" counts it, the day header loses its actions. The card counts only the open rest ("5 entries · Tue 15 – Wed 16 Dec · 13:45 h") and confirms in green: "Mon 14 saved: 2 entries, 4:45 h are recorded. The rest stays proposed."
- **One day discarded** (`1309:4681`): no dialog; the day's proposed cells empty, all sums follow, and a toast says "Wed 16 discarded · 3 proposed entries, 7:15 h" with "Undo". The dialog stays for the whole proposal.
- **Rejected on 2026-12-17:** variant A, a row "Proposal for the day" between the sum rows (actions mixed into the numbers, far from the day; archived); a small chip with only ✓ and × icons (too subtle); a tinted dashed block with a "Discard" link (user wanted normal buttons).
- **Several entries in one cell** (`1309:5196`, `1309:5720`, 2026-12-17, not confirmed yet): today a cell with several entries of the same row and day shows "…" and a click leads to the day view, which loses the week. Proposed: the cell shows the sum with a small dark count badge ("2") and a second offset edge, so it reads as a stack; the tooltip says "2 entries · 0:45 + 0:15 · click to edit". A click opens the same modal as a proposed entry, titled with the row ("HubbS – Öffentlich/Wartung", "Mon 14 Dec 2026 · 2 entries · 1:00 h"); the shared context (ticket or customer, billing account) stands once at the top, every entry is a card with duration, description, "Non-billable" and "Remove", followed by "+ Add entry". Expanding the row into sub-rows was rejected: the nth entries of different days have nothing in common and the descriptions still would not fit. In code each entry is edited by its id; `WeekSheet::planCell` today refuses such cells ("This day already has several entries. Edit them one by one.") and has to accept the modal's changes instead.
- **Non-billable per entry** (user request 2026-12-17): the entry modal carries a checkbox "Non-billable" below the billing account, hint "Recorded as your time, never put on a billing sheet." It is in the proposed entry modal (`1309:428`, `1309:3061`) and on every card of the multi-entry modal. Missing in `next`: a worklog has no such flag, only the account's `billing_type`; `billing_status` (open, draft, billed) is the sheet state. It needs a new boolean on the worklog, excluded from billing sheets and the billing report. Decided 2026-12-18: non-billable time counts against the account's budget, because the budget measures the work, not the invoice; it only stays off billing sheets and the billing report.
- **Missing in `next` for per day:** saving is week-wide and all or nothing (`WorklogWeekForm`, `WeekSheet`), and discarding works only on the whole Submission (`SubmissionReviewForm::discard`). Both need a day-scoped action: save the proposed entries of one date (unsaved edits on other days stay in the form) and delete a Submission's entries of one date. The Submission stays `proposed` until its last entry is booked or discarded, as `WeekSheet::closeBookedProposal` already handles for weeks.

## Findings worth keeping

- Production (`app.bakers.build`) is older than `next`. Production still shows the old list row with the creator's avatar and name; `next` already renders a table with a small "by …".
- The captured ticket detail page is 2102 px wide at a 1440 px viewport because the links band overflows. Moving the links into the right column, as v2 and v3 do, removes that.
- The app colours the current state only in the state-flow bar of the ticket detail (`components/state-flow/state-flow.twig`): plan and claimed use the lease colour, working, running and done the running colour, and only review has a filled chip (rose).
- Upsun Dispatch was named as a reference. Its public pages show no screenshot of a list or run view, so nothing visual was taken from it.

- Insights in the live app (2026-12-17, workspace keytec) has three tabs: Overview (throughput, runs per ticket, rating, AI usage, new vs. done, tokens by model and project, Projects and People tables), Billing report (hours per account or person with Open, Draft and Billed; it states that it shows no prices or costs) and Billing sheets (an empty table). The proposed Budgets tab would be the first Insights page with money. Nearly every live project has only its default account without an external ID.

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

- Breadcrumbs (2026-12-17) use the component "Breadcrumb · Separator" (`1280:1123`, a chevron) instead of "/": 14 px medium, 8 px between items, no icons, ancestors muted, the current item (the ticket key) in ink, 8 px above the title. Applied to ticket detail v3, the project billing list and the billing account detail pages.
- The sidebar in every current screen follows the live app (checked 2026-12-17): Projects lists each project with its avatar and an indented "Tickets"; a project page (also its Billing tab) marks the project row, the ticket list and ticket detail mark that project's "Tickets", My time marks "My work", Insights marks "Insights". Teams is collapsed.
- Never change existing Figma screens, variables, text styles or library components without being asked. Proposals go into their own section; "Vorher" frames are clones.
- The proposals bind colours to the variable collection "BB · Vorschlag CI" where a token exists.
- To capture an authenticated local page into Figma: load the Figma capture script in the browser session, call `captureForDesign` without awaiting it, wait for the submit response, then poll the capture. Pass the node id of a section so the capture lands there.
- Figma's image generation places a temporary frame on the first page ("Strategy & Branding"); copy the image hash and delete the frame. Each generation uses Figma AI credits.
- Local setup for a fresh capture: DDEV with the `recipe-test` seed, see `docs/bakers/testing.md`.
