# Ticket Testing tab and add-on extension points — design

Ticket: BAKERS-507. Supersedes spec bfa9fdbd (placement of the Ports card only). Builds on PR #449
(head `2823a9a3`), which stays on the branch as the first increment.

## Intent

A reviewer should find how to test a ticket, and the preview to test it on, without searching.
Since 2026-12-07 Share tunnels hides in More → Addons at the bottom of the page. A reviewer on
another ticket looked for it and did not find it. PR #449 hard-wired the Ports card below Reviews.
cw (2026-12-09) wants a broader solution:

1. a **Testing** tab on every ticket, which shows the agent's testing instruction;
2. **extension points**, as in Storybook: named places that add-ons attach themselves to, so no add-on
   is hard-wired into a page;
3. the same logic in `bakers ui` (TUI), not only on the web.

## Goals

- **G1 Extension points.** One fixed, shared list of named places, starting with exactly two:
  - `TICKET_OVERVIEW_SIDEBAR`: the ticket Overview's right column, directly below Reviews (where
    PR #449 put the card).
  - `TICKET_TESTING_SIDEBAR`: beside the testing instruction on the Testing tab.

  Each name means the same spot on the web and in `bakers ui`.
- **G2 Add-ons declare their places.** An add-on definition gets an optional `slots` list.
  - Each entry is `{ slot: <extension point name>, weight?: <integer, default 0> }`, for example
    `slots: [{ slot: 'TICKET_TESTING_SIDEBAR', weight: 10 }, { slot: 'TICKET_OVERVIEW_SIDEBAR' }]`.
  - One add-on may declare several entry points (decided by cw, 2026-12-09). Each slot appears at most
    once per add-on; a duplicate is ignored after the first.
  - Within one place, add-ons are ordered by weight ascending, then by label (decided by cw: "weight
    to arrange the order"). The same order holds on web and in `bakers ui`.
  - An entry covers the whole add-on (all its messages). bakers.build renders the add-on's card
    (messages plus the viewer's own newest answer, exactly as today) in each declared place.
  - With no `slots`, the add-on appears only in More → Addons, as on `next` today.
- **G3 Ports declares both places** (decided by me, not by cw, because cw did not pick).
  This keeps qualification AC1: Share tunnels sits below Reviews.
- **G4 Testing tab.** The ticket gets a **Testing** tab on the web and in `bakers ui`, always present.
  - With no `testing_instruction` comment it says "Nothing to test yet."
  - Otherwise it shows the newest published `testing_instruction` comment the viewer may read, as
    Markdown. Its login links stay clickable.
  - Beside it, the `TICKET_TESTING_SIDEBAR` place.
- **G5 Comment type `testing_instruction`.** A conventional comment type. It is free text on
  `bb_comment.type`, so there is no schema change. It is added to the field description's list of
  conventional values.
- **G6 The agent writes it.** At the end of `working`, the agent publishes a `testing_instruction`
  comment:
  - what changed for a tester;
  - the steps to check it;
  - one login entry point per `test_as` persona (WORKFLOW.md › `bb-phase-outtake` link form);
  - the preview, if one is running.

  It is written by the bb-workflow working reference (`.claude/skills/bakers-build/skills/bb-workflow/references/working.md` › outtake).
  The coding comment keeps its own per-AC evidence and logins.
- **G7 Docs** describe the extension points, the Testing tab and the new comment type:
  - `web/modules/custom/bb_addon/README.md`;
  - `docs/addons/ports.md`;
  - `docs/skills-and-workflows/accept-results.md` step 2;
  - the add-on authoring docs wherever `messages`/`label`/`icon` of a preset's `inbox` are documented.

## Kept from the qualification (f619d5fd)

- AC2: an extension point with no add-on renders nothing: no heading, no empty card.
- AC3: the viewer sees only their own newest answer. Messages they lack the operation for stay hidden.
  An offline runner greys the messages out.
- AC4: More → Addons and its dialog stay. The dialog lists every add-on, declared slots or not. Its
  separate ids from PR #449 stay.
- AC5: Designbook scenes show the new spots, and the live pages match them.

## Non-goals

- Extension points beyond the two above (no run page, list or header slots yet).
- Per-message placement. `slots` covers the whole add-on.
- Add-ons rendering their own UI. A slot shows the standard add-on card; the add-on supplies only messages and answers.
- Showing other people's answers (AC3 decision stands).
- The review gate: whether a review counts as verdict or merge authorization (cw, 2026-12-09).
- The review list (BAKERS-508 keeps it). The review request comment and mail timing (BAKERS-510 keeps them).
- Login-link content (BAKERS-481) and preview credentials (BAKERS-474). They will appear in the
  Testing slot once Ports or another add-on serves them, but this ticket does not build them.

## Anti-goals

- Hard-wiring any specific add-on (Ports) into a page or a TUI screen again.
- Two diverging lists of extension point names (web and TUI).
- An add-on contract bump that makes conductors on an older `bakers` fail to register.

## Constraints

- **Contract stays 2.** `slots` is optional and additive in
  `web/modules/custom/bb_addon/schemas/addon-definition.v2.schema.json`, which has
  `additionalProperties: false`, so the schema must list it.
  - The schema types `slots` as an array of `{slot: string, weight?: integer}` objects. It does not enumerate the names.
  - The server **ignores** slot names it does not know: it stores them, but no place renders them.
  - It never rejects the add-on for them. A rejection would drop it from every place, because
    `AddonsRegisterResource::leaveOtherVersions()` removes the conductor from the add-on's previous
    rows. The add-on stays reachable through More → Addons.
  - Older conductors send no `slots`.
  - **Release order:** a server from before this change rejects any definition with `slots`
    (`additionalProperties: false`). The server change therefore ships no later than the `bakers`
    release that adds `slots` to Ports. Both come from this one PR; the plan's delivery notes say so.
- **CLI path.** `slots` follows the path `icon` already takes:
  1. the preset `inbox` type (`bakers-cli/conductor/src/plugins/message.ts`);
  2. the definition sent on register (`AddonDefinitionV2`, `bakers-cli/conductor/src/plugins/remote.ts`);
  3. the stored `definition`;
  4. the read model (`AddonReadModel`, `GET /jsonapi/bakers/addons/ticket/{ticket}`);
  5. the TUI data type (`bakers-cli/addons/bakers-ui/src/Entity/ticket/Data/addons.ts`).

  A changed definition gives a new `bb_addon` row (fingerprint), which is existing behaviour.
- **One list of names, mirrored.** The names live once on each side:
  - a PHP constant list in `bb_addon`;
  - a TS constant in `bakers-ui` next to `Entity/ticket/placement.ts`.

  A contract test compares them, the way `placement.test.ts` compares placement with the web config.
- **Standard Drupal** (docs/bakers/conventions.md):
  - The web Testing tab is a View page display owning its route, like `view.ticket_comments.comments`:
    a local task on `entity.bb_ticket.canonical`, placed between Overview and Comments.
  - It has a contextual ticket filter, the newest `testing_instruction` comment and empty text.
  - Its layout comes from Display Builder. No custom controller only to render it, and no new island.
- **The web slot** is the existing `bb_ticket_addons` UI Patterns source with a new setting, the
  slot name. It renders only add-ons whose `slots` contain that name, in weight order, and nothing when there are none.
  The PR #449 row in `core.entity_view_display.bb_ticket.bb_ticket.full.yml` becomes this source with
  `TICKET_OVERVIEW_SIDEBAR`. Config changes go in both homes (`config/sync/**` and the recipe).
- **DOM ids.** Each card copy on a page keeps ids unique and swaps only itself. PR #449 did this for
  `placement=dialog`. The slot copies follow the same pattern (`placement=<slot>`). The Overview card
  keeps today's `bakers-addons-card` ids, so existing tests and the dialog fix stay valid.
- **TUI:**
  - `Entity/ticket/placement.ts` gains the slot in the inspector, replacing today's hard-wired
    `ADDONS_KEY` card in `ticket-content`.
  - A new `ticket.testing` screen registers a ticket tab, as `ticket-runs.ts` does
    (`tab: {id, label: 'Testing', scope: 'ticket', weight}`), placed between Overview and Runs.
  - `bakers ui` reads the testing instruction through the existing comment read.
  - The TUI keeps a way to every add-on, mirroring web More → Addons. The ticket's actions
    (`Screen/ticket-actions.ts`) get an **Addons** entry that opens the existing `ticket.addons` screen.
    Today the only way in is `openAddons()` from the hard-wired card, which goes away.
  - Lists-only-open does not apply, because this is a detail screen.
- **Designbook** owns scene changes:
  - the Testing tab scene in `web/themes/custom/bb_theme/designbook/sections/tickets/`, with and without an instruction, with the Ports card in the slot;
  - the Overview scene keeps the card below Reviews.

  Changes go through the Designbook skills (WORKFLOW.md work hints).
- **TicketDocuments** (Overview Documents switcher) does **not** list `testing_instruction`. It has
  its own tab. My call: this avoids showing it twice.

## Decided by cw

- Testing tab, always present, with the newest `testing_instruction` (scope change 1f7f8cd4, 2026-12-09).
- Comment type, tab and agent step all in this ticket.
- Add-ons attach themselves through extension points, Storybook-style, named like
  `TICKET_TESTING_SIDEBAR` (session 2026-12-09).
- The same logic in the TUI (session 2026-12-09). This adds to the qualification, which had the TUI out of scope.
- Per-add-on `slots` with several entry points and a weight each (session 2026-12-09), contract stays 2, undeclared add-ons only in More → Addons, two starting
  slots, the agent step in the working reference ("okay lets go" to the listed defaults, 2026-12-09).
- Review gate unchanged. Split with BAKERS-508/510 as in 1f7f8cd4.

## My calls (check these)

- Ports declares both slots.
- Unknown slot names are ignored, not rejected, and the server ships no later than the CLI.
- The TUI gets an Addons entry in the ticket actions as its More → Addons.
- `testing_instruction` stays out of the Overview Documents switcher.
- The Testing tab order: web Overview, Testing, Comments, Runs; TUI the same relative position.
- Visibility: the Testing tab follows ticket view access. The comment follows the existing comment
  access, so `north-guest` sees what they see today and nothing more.

## Left to the builder

- Exact PHP/TS constant names and file placement of the slot list.
- How `bb_ticket_addons` takes its slot setting (plugin configuration vs. a derivative per slot).
- Wording of the empty state beyond "Nothing to test yet.", and the instruction template's headings.
- Test seams, following the `testing` skill. They must cover:
  - the slot filter;
  - an unknown slot name being ignored while the add-on still registers;
  - an old definition without `slots`;
  - ordering by weight, then label, with several add-ons in one place;
  - one add-on in two places;
  - the Testing tab with and without an instruction;
  - the TUI tab;
  - the name-list contract.
