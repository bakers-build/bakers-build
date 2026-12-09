# Ticket Testing tab and add-on extension points — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add-ons attach themselves to named extension points, ordered by weight, on the web ticket page and in `bakers ui`. Every ticket gets a Testing tab with the agent's newest `testing_instruction`, and the agent writes it at the end of `working`.

**Architecture:**
- **Name lists:** one list of slot names on each side, compared by a contract test:
  - PHP: `Drupal\bb_addon\AddonSlots`;
  - TS: `bakers-ui/src/Entity/ticket/addon-slots.ts`.
- **Declaring slots:** add-ons declare `slots: [{slot, weight?}]` in their contract-2 definition, carried along the path `icon` takes: CLI preset → registration → stored definition → read model → TUI.
- **Web slots:** `bb_ticket_addons` UI Patterns source with a `slot` setting.
- **TUI slots:** the Overview card and the Testing screen filter add-ons through one helper.
- **Testing tab:** a web View page display (`view.ticket_testing.testing`) and a TUI screen (`ticket.testing`).

**Tech Stack:** Drupal 11 (UI Patterns 2, Display Builder, Views, Kernel tests), TypeScript (`bakers-cli`, vitest), Playwright BDD, Designbook.

**Spec:** `docs/superpowers/specs/2026-12-09-ticket-testing-tab-and-addon-slots-design.md`

## Global Constraints

- **Slot names, exactly:** `TICKET_OVERVIEW_SIDEBAR` and `TICKET_TESTING_SIDEBAR`.
- **Add-on contract stays `2`.**
  - `slots` is optional, an array of `{ slot: string, weight?: integer }`, with weight defaulting to `0`.
  - Unknown slot names are stored and ignored, never rejected.
  - A duplicate slot within one add-on counts once, the first entry winning.
- **Order within a slot:** weight ascending, then add-on label (`label`, else `name`), case-insensitive.
- **Placement:** an add-on without `slots` appears only in More → Addons (web) or the TUI `ticket.addons` screen. Both list every add-on, in the slot-independent order used today.
- **Ports** declares `[{slot:'TICKET_OVERVIEW_SIDEBAR'}, {slot:'TICKET_TESTING_SIDEBAR'}]`.
- **Comment type** `testing_instruction` is free text on `bb_comment.type`, with no schema change. It is not listed in `TicketDocuments::labels()` or `TICKET_DOCUMENTS`.
- **Empty Testing tab** reads exactly `Nothing to test yet.`
- **Web tab order:**
  - Overview (0), Testing (1), Comments (2), Runs (3), Activity (4);
  - the bb_activity task weight moves from 3 to 4.
- **TUI tab weight:** Testing `20`, between Overview `10` and Runs `40`.
- **Card DOM ids:**
  - `TICKET_OVERVIEW_SIDEBAR` keeps `bakers-addons-card` / `addon_panel`;
  - `TICKET_TESTING_SIDEBAR` uses `bakers-addons-card-testing` / `addon_panel_testing`;
  - the dialog keeps `bakers-addons-card-dialog` / `addon_panel_dialog`.
- **Config in two homes:** `config/sync/**` and `recipes/bakers/config/**`, identical.
- **English only.** Theme artifacts only through Designbook skills.
- **Unchanged from today:**
  - the viewer sees only their own newest answer;
  - messages the viewer lacks the operation for are hidden;
  - an offline runner greys the messages out.
- **Release order:** the server ships no later than the `bakers` release carrying Ports' `slots`.

## Review Focus

1. **Older conductors.** A definition without `slots` still registers and shows in More → Addons, not on the Overview. Tested in Task 1 (`testDefinitionWithoutSlotsIsValid`) and Task 2 (`testAddonWithoutSlotsOnlyInDialog`).
2. **Unknown slots.** A slot name this server does not know keeps the add-on registered and reachable through More → Addons. Tested in Task 1 (`testUnknownSlotNameIsAccepted`).
3. **Several add-ons in one slot.** Tab order follows weight, then label, the same on web and TUI. Tested in Task 2 (`testSlotOrdersByWeightThenLabel`) and Task 4 (`addonsInSlot orders by weight then label`).
4. **Two cards on one page.** A send or poll in the Testing card must not swap the Overview card or the dialog. Ids are distinct per slot, and the Overview and Testing cards are never on one page. Tested in Task 2 (`testSlotCardsUseTheirOwnIds`).
5. **Instruction visibility.** A guest sees the Testing tab with the same comment access as the Comments tab, and an unpublished instruction is never shown. Tested in Task 6 (`testUnpublishedInstructionIsHidden`, `testGuestSeesTabLikeComments`).

---

### Task 1: Server accepts and exposes `slots`

**Files:**
- Create: `web/modules/custom/bb_addon/src/AddonSlots.php`
- Modify: `web/modules/custom/bb_addon/schemas/addon-definition.v2.schema.json` (add `slots`)
- Modify: `web/modules/custom/bb_addon/src/AddonReadModel.php` (`entry()` gains `slots`)
- Test: `web/modules/custom/bb_addon/tests/src/Kernel/AddonContractValidatorTest.php`, `AddonResourceTest.php`

**Interfaces:**
- Produces:
  - `final class AddonSlots` with `public const string OVERVIEW_SIDEBAR = 'TICKET_OVERVIEW_SIDEBAR'`, `public const string TESTING_SIDEBAR = 'TICKET_TESTING_SIDEBAR'` and `public const array ALL = [self::OVERVIEW_SIDEBAR, self::TESTING_SIDEBAR]`.
  - `public static function declared(array $definition): array<string,int>`: slot → weight. Unknown names are kept; duplicates go first-wins.
  - `public static function inSlot(array $addons, string $slot): array<string, BbAddonInterface>`: keyed by name, filtered and sorted per Global Constraints.
  - The read model entry gains `'slots' => list<array{slot: string, weight: int}>`, normalised by `declared()`.

- [ ] **Step 1: Write the failing tests.** In `AddonContractValidatorTest`:
  - `testDefinitionWithSlotsIsValid`: `slots: [{slot:'TICKET_TESTING_SIDEBAR', weight: 5}]` gives `[]` errors.
  - `testDefinitionWithoutSlotsIsValid`.
  - `testUnknownSlotNameIsAccepted`: `slots: [{slot:'NOPE'}]` gives `[]`.
  - `testSlotWeightMustBeInteger`: `weight: 'a'` gives an error whose path starts with `slots.0`.

  In `AddonResourceTest`, `testReadModelCarriesSlots`: the definition `slots: [{slot:'TICKET_TESTING_SIDEBAR'}, {slot:'TICKET_TESTING_SIDEBAR', weight: 9}]` reads as `slots == [['slot'=>'TICKET_TESTING_SIDEBAR','weight'=>0]]`.
- [ ] **Step 2: Run them and confirm the failure.** Run `provision_exec('phpunit', ['web/modules/custom/bb_addon/tests/src/Kernel/AddonContractValidatorTest.php', 'web/modules/custom/bb_addon/tests/src/Kernel/AddonResourceTest.php'])`. Expected: FAIL, because `slots` is not allowed (`additionalProperties`) and the read model has no `slots` key.
- [ ] **Step 3: Implement.**
  - Schema: `"slots": {"type":"array","items":{"type":"object","additionalProperties":false,"required":["slot"],"properties":{"slot":{"type":"string","minLength":1},"weight":{"type":"integer"}}}}`.
  - `AddonSlots`, with `inSlot()` using `declared()` and `BbAddonInterface::label()`.
  - The read model `slots` key.
- [ ] **Step 4: Run the tests and confirm GREEN** (same command).
- [ ] **Step 5: Commit** `feat(bb_addon): let add-ons declare extension points with a weight`.

### Task 2: Web slot cards

**Files:**
- Modify: `web/modules/custom/bb_addon/src/Plugin/UiPatterns/Source/BbTicketAddonsSource.php`
  - new setting `slot`, a select over `AddonSlots::ALL`, default `TICKET_OVERVIEW_SIDEBAR`;
  - `settingsForm()` and `defaultSettings()` as other bb sources do.
- Modify: `src/Controller/TicketAddonsController.php`
  - `overlay(BbTicketInterface $bb_ticket, string $addon_name = '')` reads `placement`;
  - `placement` is `dialog` (all add-ons), a slot name (`AddonSlots::inSlot()`), or absent, which means `TICKET_OVERVIEW_SIDEBAR`;
  - card id, island placement and form-id suffix per Global Constraints.
- Modify: `src/AddonOverlayUrls.php`
  - add `public static function slotOverlay(BbTicketInterface $ticket, string $slot, string $addon = ''): Url`;
  - Overview keeps today's `overlay()` URL without `placement`.
- Modify: `src/Island/AddonsIslandHost.php`: add the `TESTING_PANEL = 'addon_panel_testing'` placement.
- Modify: `src/Form/AddonMessageForm.php`: the `-testing` id suffix, beside `-dialog`.
- Modify: `config/sync/core.entity_view_display.bb_ticket.bb_ticket.full.yml` and the recipe copy. Node `ticket_addons_card` gains `slot: TICKET_OVERVIEW_SIDEBAR`.
- Test: `tests/src/Kernel/AddonMessagePanelTest.php`

**Interfaces:**
- Consumes: `AddonSlots::inSlot()`, `AddonSlots::OVERVIEW_SIDEBAR`, `AddonSlots::TESTING_SIDEBAR` (Task 1).
- Produces:
  - the source setting `slot`;
  - the query value `placement=<slot name>`, consumed by Task 6's config.

- [ ] **Step 1: Write the failing tests** in `AddonMessagePanelTest`:
  - `testAddonWithoutSlotsOnlyInDialog`: an add-on with no `slots` renders nothing for the source with `slot=TICKET_OVERVIEW_SIDEBAR`, and its button is in the `placement=dialog` card.
  - `testSlotOrdersByWeightThenLabel`: add-ons `b` (weight 0, label "Beta"), `a` (weight 0, label "alpha") and `z` (weight -1) in `TICKET_TESTING_SIDEBAR` give the tab order `z`, `a`, `b`.
  - `testSlotCardsUseTheirOwnIds`: the testing card has the id `bakers-addons-card-testing` and the island placement `addon_panel_testing`. The Overview card keeps `bakers-addons-card`.
  - `testOneAddonInTwoSlots`: Ports-shaped `slots` render in both.
  - Keep `testInlineCardKeepsTodaysIds` and `testDialogCardUsesItsOwnIds` unchanged. The fixture's add-on in those gets `slots: [{slot:'TICKET_OVERVIEW_SIDEBAR'}]` in `AddonFixtureTrait`; that is a fixture-only change.
- [ ] **Step 2: Run** `provision_exec('phpunit', ['web/modules/custom/bb_addon/tests'])`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the files above.
- [ ] **Step 4: Run** the same command, plus `provision_exec('phpunit', ['web/modules/custom/bb_core/tests/src/Kernel/TicketDetailScreenTest.php'])`. Expected: all PASS.
- [ ] **Step 5: Commit** `feat(bb_addon): render add-ons in their declared extension points`.

### Task 3: CLI carries `slots`; Ports declares both

**Files:**
- Modify: `bakers-cli/conductor/src/plugins/message.ts`
  - `InboxMessages.slots?: AddonSlotEntry[]`, `LoadedInbox.slots?`;
  - `loadInbox` validates each entry: `slot` a non-empty string, `weight` an integer when present. It throws `addon <name>: slots.<i>: …` otherwise. Unknown names pass.
- Modify: `bakers-cli/conductor/src/plugins/remote.ts`: `AddonDefinitionV2.slots?: AddonSlotEntry[]`.
- Modify: `bakers-cli/conductor/src/core/inbox-runtime.ts:62`: pass `slots` like `icon`.
- Modify: `bakers-cli/addons/ports/src/preset.ts`: `inbox.slots` per Global Constraints.
- Test:
  - `bakers-cli/conductor/tests/plugins/inbox-load.test.ts`;
  - `bakers-cli/conductor/tests/core/inbox-runtime.test.ts`;
  - `bakers-cli/addons/ports/tests/preset.test.ts`.

**Interfaces:**
- Produces: `export interface AddonSlotEntry { slot: string; weight?: number }` in `message.ts`.

- [ ] **Step 1: Write the failing tests.**
  - `loadInbox keeps slots`.
  - `loadInbox rejects a non-integer slot weight`, with the message containing `slots.0`.
  - `loadInbox accepts an unknown slot name`.
  - `registration sends slots only when declared`: no `slots` key when absent.
  - `ports declares the overview and testing sidebars`.
- [ ] **Step 2: Run** `cd bakers-cli && pnpm --filter @bakers-build/conductor exec vitest run tests/plugins/inbox-load.test.ts tests/core/inbox-runtime.test.ts && pnpm --filter @bakers-build/ports exec vitest run tests/preset.test.ts`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(cli): add-ons declare extension points; Ports shows in both`.

### Task 4: Shared slot list and TUI Overview card

**Files:**
- Create: `bakers-cli/addons/bakers-ui/src/Entity/ticket/addon-slots.ts`
- Modify: `src/Entity/ticket/Data/addons.ts`: `TicketAddon.slots: { slot: string; weight: number }[]`, defaulting to `[]` when absent.
- Modify: `src/Entity/ticket/Component/ticket-content/index.ts`
  - export `addonsCard`;
  - add a `slot` parameter;
  - the Overview passes `TICKET_OVERVIEW_SIDEBAR`.
- Modify: `src/Entity/ticket/Screen/ticket-content-screen.ts`
  - key `a` gives the command `open-addons`, which navigates to `ticket.addons`, offered when `addonsPreview.addons.length > 0`;
  - footer `actionItem('detail-addons', 'a', 'addons')`;
  - check that `a` is unbound on this screen first.
- Test:
  - Create `bakers-cli/addons/bakers-ui/tests/Entity/ticket/addon-slots.test.ts`;
  - extend `tests/Entity/ticket/Component/ticket-content/*`.

**Interfaces:**
- Produces:
  - `export const ADDON_SLOTS = ['TICKET_OVERVIEW_SIDEBAR', 'TICKET_TESTING_SIDEBAR'] as const; export type AddonSlot = (typeof ADDON_SLOTS)[number];`
  - `export function addonsInSlot(addons: readonly TicketAddon[], slot: AddonSlot): TicketAddon[]`
  - `addonsCard(id, preview, slot, onOpen, selected)`

- [ ] **Step 1: Write the failing tests.**
  - `ADDON_SLOTS equals AddonSlots::ALL`: read `web/modules/custom/bb_addon/src/AddonSlots.php` as text and extract the constant values, the way `placement.test.ts` reads web config through `web-placement.ts`.
  - `addonsInSlot orders by weight then label`: the same data as Task 2.
  - `addonsInSlot skips add-ons without the slot`.
  - `overview card omits an add-on without slots`.
  - `a opens the addons screen`.
- [ ] **Step 2: Run** `cd bakers-cli && pnpm --filter @bakers-build/bakers-ui exec vitest run tests/Entity/ticket`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(bakers-ui): place add-ons by extension point; a opens all add-ons`.

### Task 5: TUI Testing tab

**Files:**
- Create: `bakers-cli/addons/bakers-ui/src/Entity/ticket/Screen/ticket-testing.ts`
  - route `{ id: 'ticket.testing', path: '/tickets/:ticketId/testing', parent: 'project.tickets', tab: { id: 'testing', label: 'Testing', scope: 'ticket', weight: 20 }, fallback: { routeId: 'my.work' }, context: ticketInputContext }`;
  - reads the ticket with `loadTicketView(context, ['comments'])`, the existing comments include;
  - picks the newest `testing_instruction` by `created`, then `drupal_internal__id`;
  - renders its Markdown through the existing markdown component (`Component/markdown`), else `Nothing to test yet.`;
  - renders the add-on card for `TICKET_TESTING_SIDEBAR` beside it, reading add-ons as `ticket-content-screen.ts` does;
  - registers the route wherever `TicketRunsScreen` is registered.
- Test: `bakers-cli/addons/bakers-ui/tests/Entity/ticket/Screen/ticket-testing.test.ts`

**Interfaces:**
- Consumes: `addonsCard`, `addonsInSlot` (Task 4).

- [ ] **Step 1: Write the failing tests.**
  - `testing tab sits between overview and runs`.
  - `shows the newest testing_instruction`: of two, the newer one.
  - `ignores other comment types`.
  - `says Nothing to test yet. without one`.
  - `shows the testing sidebar card`.
- [ ] **Step 2: Run** `pnpm --filter @bakers-build/bakers-ui exec vitest run tests/Entity/ticket/Screen/ticket-testing.test.ts`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command. Expected: PASS.
- [ ] **Step 5: Commit** `feat(bakers-ui): Testing tab`.

### Task 6: Web Testing tab

**Files:**
- Create: `config/sync/views.view.ticket_testing.yml` and `recipes/bakers/config/views.view.ticket_testing.yml`.
  - Modelled on `views.view.ticket_comments` display `comments`:
    - path `_workspace/%bb_workspace/ticket/%bb_ticket/testing`;
    - the same contextual ticket argument;
    - filters `type = testing_instruction` and `status = 1`;
    - sort `created DESC`, `id DESC`;
    - `items_per_page: 1`;
    - the same row rendering as the comments list;
    - `bb_empty` text `Nothing to test yet.`
  - Display Builder `bb_theme:canvas`: `main` holds the rows, `inspector` holds `bb_route_ticket_view` with `view_mode: testing_sidebar`.
- Create, in both homes:
  - `core.entity_view_mode.bb_ticket.testing_sidebar.yml`;
  - `core.entity_view_display.bb_ticket.bb_ticket.testing_sidebar.yml`, with one node `bb_ticket_addons` with `slot: TICKET_TESTING_SIDEBAR`.
- Modify: `web/modules/custom/bb_core/bb_core.links.task.yml`
  - `view.ticket_testing.testing`: title `Testing`, `base_route: entity.bb_ticket.canonical`, weight 1;
  - Comments → 2, Runs → 3.
- Modify: `web/modules/custom/bb_activity/bb_activity.links.task.yml`: Activity weight 3 → 4.
- Modify: `web/modules/custom/bb_core/src/Entity/BbComment.php:165`: add `testing_instruction` to the conventional values.
- Test:
  - `web/modules/custom/bb_core/tests/src/Kernel/TicketDetailTabsTest.php`;
  - Create `web/modules/custom/bb_core/tests/src/Kernel/TicketTestingTabTest.php`;
  - Create `tests/playwright/features/tickets/ticket-testing.feature`, reusing the steps in `steps/tickets/ticket-addons.steps.ts`. Add-on-agnostic steps that fit move to a capability step file.

**Interfaces:**
- Consumes: the source setting `slot` (Task 2).

- [ ] **Step 1: Write the failing tests.**
  - `TicketDetailTabsTest::testTabOrder`: Overview, Testing, Comments, Runs, Activity.
  - `TicketTestingTabTest`:
    - `testShowsNewestInstruction`;
    - `testEmptyText`: `Nothing to test yet.`;
    - `testUnpublishedInstructionIsHidden`;
    - `testOtherTypesIgnored`;
    - `testGuestSeesTabLikeComments`: the same access result as `view.ticket_comments.comments` for a guest.
  - Feature scenarios:
    - "A listed reviewer finds Share tunnels on the Testing tab";
    - "The Testing tab says there is nothing to test";
    - "An add-on without extension points shows only under More → Addons".
- [ ] **Step 2: Run** `provision_exec('phpunit', ['web/modules/custom/bb_core/tests/src/Kernel/TicketDetailTabsTest.php', 'web/modules/custom/bb_core/tests/src/Kernel/TicketTestingTabTest.php'])` and `provision_exec('playwright', ['features/tickets/ticket-testing.feature'])`. Expected: FAIL.
- [ ] **Step 3: Implement** the config, the task and the description. Then run `bash tests/config-sync/check-config-sync.sh`.
- [ ] **Step 4: Run** both commands. Expected: PASS. Also rerun `features/tickets/ticket-addons.feature`.
- [ ] **Step 5: Commit** `feat(bb_core): Testing tab on the ticket page`.

### Task 7: Designbook scenes

**Files:**
- Modify: `web/themes/custom/bb_theme/designbook/sections/tickets/tickets.section.scenes.yml`
  - new scenes `ticket-detail (testing)` and `ticket-detail (testing, empty)`;
  - the in-review scene keeps the card below Reviews.

- [ ] **Step 1:** Load `designbook:design-screen` and follow it, running every Designbook command through `provision_exec('designbook', …)`.
- [ ] **Step 2: Run** `designbook validate` on the file, `storybook check` on the new scenes, and `design-verify` against `north-lead@/bakers/ticket/<id>/testing`. Expected: valid, 0 console errors, no design-verify findings (repair through `designbook:repair`).
- [ ] **Step 3: Commit** `feat(bb_theme): Testing tab scenes`.

### Task 8: Agent writes `testing_instruction`; docs

**Files:**
- Modify: `.claude/skills/bakers-build/skills/bb-workflow/references/working.md` › `## outtake`. Before the coding comment, publish a `testing_instruction` comment via ticket writes. It contains:
  - what changed for a tester;
  - the steps;
  - one login entry point per `test_as` persona (`bb-phase-outtake` link form);
  - the preview URL if one is running.

  Use `mattpocock-skills:writing-for-agents` and `ponytail:ponytail` (WORKFLOW hints).
- Modify: `.claude/skills/bakers-build/skills/bb-workflow/references/outtake/working.md`, only if it lists the published comments.
- Modify the docs:
  - `web/modules/custom/bb_addon/README.md`: the ticket addons card becomes "Extension points";
  - `docs/addons/ports.md`;
  - `docs/skills-and-workflows/accept-results.md` step 2: the Testing tab;
  - `docs/addons/build/messages.md`: `slots`, weight, names, release order.

- [ ] **Step 1: Run** `cd bakers-cli && pnpm --filter @bakers-build/core test && pnpm lint`, and `cd docs && pnpm build && node --test scripts/manual.test.mjs scripts/marketplace.test.mjs scripts/addon-options.test.mjs`. Expected: PASS before and after the edit; adjust a skill contract test only if it pins the outtake list.
- [ ] **Step 2: Commit** `docs: extension points, the Testing tab and the testing instruction`.

### Task 9: Validate rows (WORKFLOW.md › bb-phase-validate)

- [ ] **Step 1: Run each matching row once on the final head.**
  - docs build and tests;
  - core tests and lint;
  - `pnpm -r run build`;
  - phpcs, phpmd and phpstan;
  - `check-config-sync.sh`;
  - theme build and Storybook build;
  - `layout-components.sh`;
  - the Web UI contract set;
  - Playwright `typecheck` and `test:unit`.

  Record each command and its result for the coding comment.
