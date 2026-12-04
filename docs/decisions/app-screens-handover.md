# App screens: design proposals in Figma (handover)

- **Status:** work in progress, 2026-12-04. Nothing in the app or in Designbook has changed; the proposals exist only in Figma.
- **Figma:** file `sr31HfHNWbCeNsxvXbt4wv`, page "Screens · Core" (`21:5`).
- **Goal:** keep the current app state in Figma and propose improvements for the central screens there, before anything changes in Designbook or the repository.

## Where things are in Figma

| What | Node | Notes |
|---|---|---|
| Current app state, 12 captured screens | section `1061:14647` | Captured 2026-12-04 from a local DDEV install of `next` with the `recipe-test` seed. Raw editable frames, not library instances. The owner moved the section on the page. |
| Old "Ist" screens from October | page "Archiv", section `1060:8508` | Archived, GAIA look. |
| Ticket detail v2 (by CW), 13 frames | `999:3851` and following | Not implemented in the app. Do not edit. |
| Proposal: ticket overview | section `1079:3337` | "Vorher" `1079:3338` is a clone of the captured screen; "Nachher" `1079:3969` is the proposal. Note `1079:4832`, legend `1104:3428`. |
| Proposal: ticket detail v3 | section `1091:3339` | Overview `1091:3343`, Comments `1092:3347`, Runs `1092:3721`, Activity `1092:4164`. Note `1091:3340`. |
| Run pulse component | set `1083:3343` (variants `1083:3337`, `1083:3340`) | Two variants with a looping smart-animate. Playback in presentation mode was not checked. |

Status pills ("Status · UMGESETZT / TEILWEISE / OFFEN / ERSETZT / NICHT GEPRÜFT") sit above the older proposal frames on "Vorschläge & Konzepte" and "Statistiken · #56". Three "OFFEN" pills of the v2 frames ended up inside the current-state section when it was moved.

## Decisions by the owner (2026-12-04)

These apply to the Figma proposals. None of them has been applied to code, CLI or docs.

1. **Type and spacing.** Type was too small and everything too tight. The proposals use a ticket title of 16 px, body text of 14–15 px and meta text of 13 px, rows of about 76 px and a 32 px content margin.
2. **Creator is not prominent.** The creator appears only in the grey meta line: `BB-142 · created 5 days ago by <name>`, following GitHub and GitLab. No creator avatar.
3. **Filters sit above the table,** as one row (scope, Phase, Assignee, Priority, Labels, More filters), not in a left column.
4. **No "Waits for you" marker.** No badge and no accent bar. `docs/decisions/app-appearance.md` still reserves butter for that meaning; whether that document changes is open.
5. **"Runner" instead of "Conductor"** and **"Phase" instead of "State"** as labels.
6. **Phases have no colour of their own.** Every phase chip is neutral and carries a progress ring: Plan empty, Working half, Review three quarters, Done full with a check, Cancelled dashed.
7. **Status sits in front of the ticket,** one glyph per row: hollow circle (no run), pulsing green dot (a run is running), red dot (the last run failed), ice shard (frozen), dark dot with a bar (blocked). Frozen and blocked replace the run dot.
8. **Status colours are strong:** green `#1FA94B`, red `#E5383B`, ice blue `#7DD3FC` / `#1E9BF0`. These are fixed values, not CI tokens yet.
9. **Assignee and runner share one column,** the person above the runner. "No runner" is grey text, not a red badge.
10. **No Runs column** in the ticket overview.
11. **Assignee avatars are AI-generated portraits:** playful, and without app colours (no rose, lime, butter, crust orange or red). The people in the mockups are fictional (Maya Lindqvist, Jonas Weber).
12. **Ticket detail keeps the structure of v2** (header, four tabs, right column with links and properties) and gets the CI look, the larger type scale and a Runs tab as a table.

## Findings worth keeping

- Production (`app.bakers.build`) is older than `next`. Production still shows the old list row with the creator's avatar and name; `next` already renders a table with a small "by …".
- The captured ticket detail page is 2102 px wide at a 1440 px viewport because the links band overflows. Moving the links into the right column, as v2 and v3 do, removes that.
- The app colours the current state only in the state-flow bar of the ticket detail (`components/state-flow/state-flow.twig`): plan and claimed use the lease colour, working, running and done the running colour, and only review has a filled chip (rose).
- Upsun Dispatch was named as a reference. Its public pages show no screenshot of a list or run view, so nothing visual was taken from it.

## Open

- Carry the nine v2 state variants (frozen, unhealthy, run failed, closed, in review, editing, actions menu, add-ons dialog) over to v3.
- Use the frozen and blocked glyphs in ticket detail v3. The status glyph in front of the ticket key in the v3 header was not checked visually.
- Ticket overview: the "Ticket" column header sits 4 px left of the titles; the tab band has a gap after "Runners"; the sidebar avatar still shows an initial.
- Whether Done and Cancelled can carry a run status at all.
- Whether the green, red and ice-blue values become status tokens, and whether butter gets a new meaning.
- Whether "Runner" and "Phase" are also renamed in the app, CLI and docs.
- Further central screens after the ticket overview and ticket detail: My work, project overview, board.
- Older open proposals: members table, runs with reason and actions, My work filter column, mobile.

## Working notes for the next session

- Never change existing Figma screens, variables, text styles or library components without being asked. Proposals go into their own section; "Vorher" frames are clones.
- The proposals bind colours to the variable collection "BB · Vorschlag CI" where a token exists.
- To capture an authenticated local page into Figma: load the Figma capture script in the browser session, call `captureForDesign` without awaiting it, wait for the submit response, then poll the capture. Pass the node id of a section so the capture lands there.
- Figma's image generation places a temporary frame on the first page ("Strategy & Branding"); copy the image hash and delete the frame. Each generation uses Figma AI credits.
- Local setup for a fresh capture: DDEV with the `recipe-test` seed, see `docs/bakers/testing.md`.
