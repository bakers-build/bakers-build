# bakers.build Addon

Addon definitions run by conductors and the cards in the ticket's extension
points. The module is the responsible
[inbox](../bb_inbox/README.md) handler for every `<addon>.<key>`
message id (contract 2: one addon registers `messages`, each message's
handler returns exactly `{ markdown }`). Contract 1 (`actions`,
views/row-actions/refresh-cadence addon UI, `bb_addon_state`) is retired;
registrations against it are rejected and their rows removed.

## Entities

- `bb_addon`: `name`, `version`, `contract`, `definition` (JSON, immutable,
  optionally carrying an inline SVG `icon`; a new icon gives a new row),
  `conductors` (who runs this version), `fingerprint` (SHA-256 of
  `definition`). One row per `(workspace, name, version, fingerprint)`: an
  identical definition shares a row, a differing one gets its own. A conductor
  resolves the row it is listed on, so its access levels are its own. Entity
  access is `administer bakers` only; product readers go through
  `AddonRepository` and check ticket or conductor access themselves.

## Contract

`schemas/addon-definition.v2.schema.json` is the addon envelope (`name`,
`version`, `contract`, `label`, the `messages` map, optional `slots`).
`AddonContractValidator`
checks it on register and delegates each message to the inbox's
`MessageContractValidator` (errors under `messages.<key>.`); the message
schemas and the payload and result validation live in
[bb_inbox](../bb_inbox/README.md). `AddonInboxSubscriber` and
`AddonMessageForm` validate a payload against its message's `input` with that
validator. A contract-1 registration is rejected by its `contract`
value alone (`AddonsRegisterResource::register()`); the `v1` schemas and
their PHP validation methods are retired along with it.

## Resources

| Route | Who | What |
|---|---|---|
| `POST /jsonapi/bakers/addons` | conductor owner | `{conductor_id, addons}`; per addon accepted (UUID) or rejected (reason); 422 when all were rejected |
| `GET /jsonapi/bakers/addons/ticket/{ticket}` | ticket viewer | the read model `bakers ui` renders |

## Link pages

`LinkEntryController` opens a project link (`hooks.links.<key>`) for a person.
All pages stand in the `bb_gate` island profile and need ticket update access;
the last two also need `view` on the message, which must be this ticket's
`links.<key>`.

| Path after the ticket's | What |
|---|---|
| `/link/{key}?<args>` | sends one message, then redirects to its page; an offline runner, an unknown key or refused arguments are explained here and send nothing |
| `/link/{key}/{message}` | while the message is open, "Link is being generated" over a moving signpost and one status line; then the redirect to the URL as `/open` does it, a page with the tunnel's user and password to copy and an *Open* button, or a notice. Read only. `?seen=<status>` is the status line's poll: an empty 204 without a change, the new line from pending to running, and once the waiting is over a line that asks a single time (`?seen=ended`) and gets `HX-Refresh`, so a slow URL is requested once |
| `/link/{key}/{message}/open` | redirects to the runner's URL, `no-store`; credentials never join it, since a `user:pass@host` page cannot rewrite its history |

No request waits for the runner. The target URL appears only in the redirect,
its credentials only on the uncached status page. A message without an answer
after `InboxPendingResource::ANSWER_WINDOW` seconds shows as timed out; reading
never changes it, and a later answer still opens. `LinkAnswer` reads the answer
and recognises a local-only link by the closing line the runner writes.

## Extension points

An addon declares where it renders with `slots: [{slot, weight?}]` (weight an
integer, default 0). `AddonSlots` holds the names, kept equal to
`bakers-cli/addons/bakers-ui/src/Entity/ticket/addon-slots.ts` by a contract
test:

- `TICKET_OVERVIEW_SIDEBAR`: the Overview right column, directly below the
  Reviews block. A reviewer starts at Reviews and finds the messages there.
- `TICKET_TESTING_SIDEBAR`: beside the testing instruction on the Testing tab
  (`testing_sidebar` view display).

`AddonSlots::declared()` keeps the first of a duplicate slot and stores
unknown names without rejecting them; `AddonSlots::inSlot()` orders a slot by
weight, then label case-insensitively. An addon without `slots` shows only in
More → Addons.

`BbTicketAddonsSource` (UI Patterns source `bb_ticket_addons`, setting
`slot`) renders one card per slot. Without an addon in the slot it renders
nothing: no heading, no empty card. The card carries no "Addons" wording.
`TicketAddonsController` builds
the card: a tab per addon (its `label`) when there is more than one, and the
`addon_panel` island (`AddonsIslandHost`, host `ticket_addons`) for the
selected addon. The panel is rendered by `AddonMessagePanelRenderer`: each
message of that addon as a single button, or a Form API form built by
`AddonMessageForm` when the message declares `input`, plus the requester's own
newest answer for that addon rendered as Markdown below the forms. Messages
the viewer lacks the ticket operation for are not rendered. A person with no
request of their own sees "You have not sent a message to this addon." below
the forms, never another person's answer. While a
message of the shown addon is pending or running the panel re-fetches itself
every 3 seconds (a tab switch re-fetches the whole card as a fragment, via
`core/drupal.htmx`, and swaps it in place). An offline conductor greys the
messages out.

**Addons** in the ticket header's More menu (`TicketAddonsAction`) opens a
card with every addon in `#bakers-overlay`. Its URLs carry
`placement=dialog`. Each copy has its own ids: the card id
`bakers-addons-card` with the suffix `-testing` or `-dialog`, the island
placement `addon_panel`, `addon_panel_testing` or `addon_panel_dialog`, and
the same suffix on form element ids. A tab switch, poll or send reaches only
the copy it came from; the other copies show it after the next page load.

## The addon overview

Workspace **Settings › Addons** (`view.addons.settings`,
`/{workspace}/settings/addons`) is the third tab after Settings and Members.
Like Members it is for workspace leads only: `BbWorkspaceRouteSubscriber`
gives every Views route under `/settings/` the `bb_workspace.update` gate. The
page is read-only and has no rail entry.

It lists every registered addon **once**, sorted by name. The `newest_per_name`
Views filter (`AddonNewestPerName`, registered by `BbAddonViewsData`) keeps
the newest row of each name, by `created` and then `id`. That row supplies the
icon, the label and the contract.

Two formatters render the rows:

- `bb_addon_definition` shows one part of the definition: `label`, `icon` or
  `versions`.
  - `versions` lists every version of the name once, newest first.
  - The icon is only ever shown as a base64 `data:` URI in the `person` mark's
    `<img>`, never printed as markup.
- `bb_addon_conductors` shows one badge per conductor and version, as
  `<conductor> <version>`, across every version of the name. A conductor appears
  only when an access-checked query returns it **and** its project belongs to
  the routed workspace, so a conductor the viewer owns in another workspace
  stays off the page.

Both formatters read the sibling rows through `AddonRepository::rowsOf()`. The
conductor badges and the `versions` part carry the `bb_addon_list` cache tag,
so a newly registered version updates the row.
