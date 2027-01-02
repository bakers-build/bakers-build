# Repository conventions

Repository-internal rules for working in the bakers.build repository. `CLAUDE.md` points
here; every entry binds.

## English only

Every document, code comment, skill, user-facing string (`t()`, route titles, config labels, Twig
literals), Designbook story, scene and sample value is English, and so are the tests asserting
them. Translate German content when you touch it.

Three exceptions:

- The public landing page has a German copy set (`docs/.vitepress/theme/landing/copy.ts`, served at
  `/de/`). Only that landing copy may be German; the docs pages, code, comments and tests stay English.
- A product that posts in a configurable language may ship its user-facing texts translated, each
  language next to English in one messages file; its code, comments and docs stay English, and its
  tests may assert the translated texts.
- Synthetic samples of an outtake or a profile wish for a reader of another language may use that
  language: the examples and fixtures in `tests/skill-eval/`, and the outtakes the skill evaluation
  tests judge and the phrases they assert. Their headings, leads, check names and comments stay English.

## Stay as close to standard Drupal as possible

Core/contrib configuration and existing extension points before custom PHP. A listing is a View
owning its route through a Views page display, with contextual filters and presentation in the
View and Display Builder. No custom controller merely to render a View, including on project/team
tab routes. Preserve route context, access checks and navigation when wiring displays.

## An island only for a concrete interaction

Add an island only for an interaction that needs island features: event handling, action links
that rebuild a specific region. A listing, exposed filters or placement on a detail/tab route
never justifies an island, host wiring or a PHP rendering wrapper.

## Config has two homes, never patch a server

Never hand-patch a live server with `drush`. Fix config in both `config/sync/**` and the matching
recipe `config/**`; entity displays, form displays and page layouts live in exactly those two
places and never in a module's `config/install` or `config/optional`. Test the recipe first,
check `config/sync` last at the same revision, and always name the `ddev init` provider
(`WORKFLOW.md` › *provision*). Environment preparation is `node .bakers/scripts/setup-worktree.mjs`;
explicit `ddev init` reinstalls the selected database. Reuse/bootstrap preserves existing data.
Project-owned QA wrappers require Composer dependencies, not addon installation or repair.

## Lists only open, details act

In `bakers ui`, a list row only opens its entity's detail screen: Enter or a click. A row carries
no other action: no row key, menu or inline control. Every action on an entity lives on its detail
screen. List-level controls not tied to a row stay: filters, search, reload, workspace switch and
create new.

Exempt: the ticket Addons tab, whose rows are the actions, and the global keys `R` and `W`.

The web UI is not bound by this rule: a list row may carry its own actions (role pick, Remove,
Revoke, an operations menu), and its primary cell links to the entity's detail page where one
exists. Members, invitations, API keys and ticket triggers have none.

## A save reports through the messenger

A web UI form reports its outcome only through the Drupal messenger and builds no messages place;
what the user sees, where focus goes and what is heard per submit kind is the design system's
[*Reporting a save*](../../web/themes/custom/bb_theme/designbook/design-system/action-pattern.md#reporting-a-save).

## Designbook owns the theme's artifacts

Components, stories, scenes, entity mappings and design tokens go through the Designbook skills
(`designbook:design-component`, `design-screen`, `design-entity`, `design-shell`, `tokens`), never
by hand. A component styles through `semantic.*`/`component.*` tokens only, never a bare
`primitive.*` reference, hand-CSS, a BEM class or an arbitrary Tailwind value. A component is delivered only if a scene reaches it; adding or
deleting a component directory amends `TARGET_COMPONENT_COUNT` in
`tests/contract/data-display-components.sh` with a paragraph saying why.

## Tests before the merge, not per revision

PHPUnit and the Playwright browser suite run once, in the CI merge gate, before the merge
request is merged (`WORKFLOW.md` › *deliver*), against the images that deploy. Every script
under `tests/contract/` runs in CI, and a script nothing in CI runs is not committed.

## `bakers ui` for a human: playground, herdr tab, always

The repository checkout commits no connection, so `bakers ui` there uses your default connection
(`~/.bakers/connections/default.js`), a live tenant. Run `.bakers/scripts/setup-test-project.sh`, then
`./bakers-cli/bin/bakers ui --config workspaces/bakers-playground/.bakers/connection.config.js` inside a tab
from `herdr tab create`. Never piped, never captured frames, never a live tenant.

## bakers CLI

After editing any bakers-CLI source: `cd bakers-cli && pnpm install && pnpm -r run build`.
`bakers-cli/` is a layered acyclic package graph (kernel → surface contract → addons → sinks)
enforced by `bakers-cli/scripts/assert-acyclic.mjs` through a vitest test; `bakers-cli/biome.json` is
the formatter and linter and `pnpm lint` the gate.

Static gates in the CI job `conductor`. Addon names and unused code that existed when they came are
baselined, so only new findings fail; size and duplication have a limit instead, and anything under
it passes. Fix a finding; extend a baseline or raise a limit only with a reason.

- **No addon import in the kernel** (`core/src`, `conductor/src`): addons depend on the kernel, never
  the reverse. `noRestrictedImports` in `bakers-cli/biome.json`.
- **No addon name in a kernel string**: a name couples like an import; let the config or the addon
  declare it. `bakers-cli/kernel.grit`; an intended default carries `biome-ignore lint/plugin: <reason>`.
- **Functions stay within cognitive complexity 90 and 550 lines**, tests exempt: larger ones are hard
  to review and test. `bakers-cli/biome.json`. The limits sit just above today's largest function and
  are no target size: split a function rather than add an ignore, and lower the limits as they shrink.
- **No unused file, export or dependency in the CLI**: dead code misleads readers and searches.
  `pnpm unused`, `bakers-cli/knip.json`, baseline `bakers-cli/.knip-suppressions.json`; after removing
  a baselined finding run `pnpm exec knip --prune-suppressions`.
- **At most 3 % duplicated code** across CLI and Drupal modules: a copy misses the next fix. Reuse what
  exists. `pnpm duplication`, `.jscpd.json`.

A site tool that skills rely on and that is added to `SITE_TOOLS`
(`bakers-cli/conductor/src/core/site-tools.ts`) raises `min_client_version` in both
`bb_core.settings` homes to the first published `next` prerelease (`X.Y.Z-next.N`) that contains
it, never to a stable version that is not yet published; an older runner silently drops the
tool from every run it starts. Every later stable satisfies that minimum, because it is cut from
`next` and sorts above its own prereleases, while the `next` channel can install it at once.
