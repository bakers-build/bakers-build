// BB-414 — the ticket detail screen (spec D9, plan Tasks 8 and 9).
//
// Every assertion here is a BROWSER assertion, for the reason BB-396 recorded
// when it restored this suite: an island is a client-side mechanism, and no
// Storybook story and no PHP test can observe whether a click kept the
// document. The detectors are the team suite's — imported, never re-invented —
// so "the document was not reloaded" means one thing across both surfaces.
//
// THE SECOND CLICK IS THE ASSERTION. See the header of steps/team/team-islands.steps.ts.
import { Given, When, Then, test } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { Drush } from '../../support/drush';
import { expect } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { PAGE_HEADER_ISLAND, markDocument } from '../../support/shell';
import { createDisposableTicket, deleteDisposableTicket, subject } from '../../support/disposable-ticket';

const { After } = createBdd(test);

/** The sub-tickets a scenario gave its disposable ticket, by uuid. */
const subTickets = new WeakMap<Page, string[]>();

After({ tags: '@feature:ticket-detail' }, async ({ page }) => {
  const uuids = subTickets.get(page) ?? [];
  subTickets.delete(page);
  deleteDisposableTicket(page);
  if (uuids.length > 0) {
    php(
      `foreach ([${uuids.map((uuid) => `"${uuid}"`).join(', ')}] as $u) { $t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", $u); if ($t) { $t->delete(); } }`,
    );
    Drush.exec('search-api:index bb_tickets');
  }
});

/**
 * Runs a PHP snippet through drush and returns its stdout.
 *
 * Shell quoting, exactly as support/steps/shell.steps.ts measured it: the snippet is
 * wrapped in SINGLE quotes, so `$vars` survive untouched and must NOT be
 * backslash-escaped. Its one rule is that the snippet contains no single quote
 * of its own — every PHP string below is double-quoted for that reason.
 */
function php(snippet: string): string {
  if (snippet.includes("'")) {
    throw new Error('A drush ev snippet must contain no single quote.');
  }
  return Drush.exec(`ev '${snippet}'`).trim();
}

/** Strips the characters that would break out of a double-quoted PHP string. */
function safe(value: string): string {
  return value.replace(/["'\\$]/g, '');
}

/**
 * The public URL of a ticket, resolved by its identifier rather than hardcoded.
 *
 * Asking Drupal for the entity's own toUrl() is what keeps the scenario working
 * through the workspace path processor, which rewrites `/bakers/…` to
 * `/_workspace/bakers/…` inbound and back outbound — and through the identifier
 * converter, which is case-insensitive while toUrl() emits the lower-cased
 * form. Neither is a fact a hardcoded path would carry.
 */
function ticketUrl(identifier: string): string {
  const url = php(
    'print (($e = current(\\Drupal::entityTypeManager()->getStorage("bb_ticket")' +
      `->loadByProperties(["identifier" => "${safe(identifier)}"]))) ? $e->toUrl()->toString() : "");`,
  );
  if (!url) {
    throw new Error(`No bb_ticket "${identifier}" exists in the seeded world.`);
  }
  return url;
}

// Registered ONCE, under Given. playwright-bdd matches a step by its TEXT and
// not by its keyword, so a second registration under When would be a duplicate
// definition and an error — the feature file is free to write either.
Given('I visit the ticket {string}', async ({ page }, identifier: string) => {
  await page.goto(ticketUrl(identifier));
  await markDocument(page);
});

When('I go back', async ({ page }) => {
  await page.goBack();
});

// ---------------------------------------------------------------------------
// The canvas (AC 3).
// ---------------------------------------------------------------------------

/** The screen's one work surface — `bb_theme:canvas`'s component root. */
const CANVAS = '[data-component-id="bb_theme:canvas"]';

Then('exactly one canvas is present in the document', async ({ page }) => {
  await expect(page.locator(CANVAS)).toHaveCount(1);
});

// Asserted against a gate screen too (a @negative-control scenario), because
// a selector with a typo in it is empty everywhere and this claim is a NEGATIVE
// on every other scenario that makes it.
Then('no canvas is present in the document', async ({ page }) => {
  await expect(page.locator(CANVAS)).toHaveCount(0);
});

Then('the canvas has no header region', async ({ page }) => {
  await expect(page.locator('[data-canvas-region="main"]')).toHaveCount(1);
  await expect(page.locator('[data-canvas-region="header"]')).toHaveCount(0);
});

Then('the canvas has a main region', async ({ page }) => {
  await expect(page.locator('[data-canvas-region="main"]')).toHaveCount(1);
});

Then('the canvas has an inspector region', async ({ page }) => {
  await expect(page.locator('[data-canvas-region="inspector"]')).toHaveCount(1);
});

// D1: "`canvas.filters` stays empty — a detail screen has no facets." The
// template drops the column entirely when its slot is empty, so the absence of
// the node is the checkable form of that decision.
Then('the canvas has no filter rail', async ({ page }) => {
  await expect(page.locator('[data-canvas-region="filters"]')).toHaveCount(0);
});

// ---------------------------------------------------------------------------
// The page header and the inspector's links (AC 4, AC 6).
// ---------------------------------------------------------------------------

const HEADER = '[data-page-header]';
const LINKS = '[data-canvas-region="inspector"]';

Then('the page header\'s breadcrumb ends with {string}', async ({ page }, last: string) => {
  const crumbs = page.locator(HEADER).getByRole('navigation', { name: 'Breadcrumb' }).getByRole('listitem');
  // The crumb carries the separator before it.
  await expect(crumbs.last()).toHaveText(new RegExp(`(^|/)\\s*${last}\\s*$`));
  expect(await crumbs.count(), 'the trail names the project and its tickets first').toBeGreaterThan(1);
});

Then('the page header offers {string} and a More menu', async ({ page }, name: string) => {
  await expect(page.locator(HEADER).getByRole('link', { name, exact: true })).toBeVisible();
  await expect(page.locator(`${HEADER} [data-action-menu] summary`)).toBeVisible();
});

Then('the page header shows the link groups {string}', async ({ page }, expected: string) => {
  const groups = page.locator(`${HEADER} [role="group"]`);
  const wanted = expected.split(',').map((label) => label.trim());
  await expect(groups).toHaveCount(wanted.length);
  expect(await groups.evaluateAll((els) => els.map((el) => el.getAttribute('aria-label')))).toEqual(wanted);
});

Then('the link group {string} under the title links {string}', async ({ page }, group: string, url: string) => {
  await expect(page.locator(`${HEADER} [role="group"][aria-label="${group}"] a[href="${url}"]`)).toHaveCount(1);
});

Then('the page header does not link {string}', async ({ page }, url: string) => {
  await expect(page.locator(`${HEADER} a[href="${url}"]`)).toHaveCount(0);
});

Then('the inspector shows no link group', async ({ page }) => {
  await expect(page.locator(`${LINKS} .link-group`)).toHaveCount(0);
});

When('I visit the Testing tab of the ticket {string}', async ({ page }, identifier: string) => {
  await page.goto(`${ticketUrl(identifier)}/testing`);
  await markDocument(page);
});

// The group by its label's text (not innerText: the label is uppercased by CSS).
const linkGroup = (page: Page, group: string) =>
  page
    .locator(`${LINKS} .link-group`)
    .filter({ has: page.locator('.link-group__label', { hasText: new RegExp(`^\\s*${group}\\s*$`) }) });

Then('the link group {string} links {string}', async ({ page }, group: string, url: string) => {
  await expect(linkGroup(page, group).locator(`a[href="${url}"]`)).toHaveCount(1);
});

Then('the link group {string} links {string} labelled {string}', async ({ page }, group: string, url: string, label: string) => {
  await expect(linkGroup(page, group).locator(`a[href="${url}"]`)).toContainText(label);
});

// ---------------------------------------------------------------------------
// The tab row (AC 8).
// ---------------------------------------------------------------------------

/**
 * The tab row, in BOTH forms the shell can produce.
 *
 * `[data-tabs]` is `bb_theme:tabs`, which the theme's menu-local-tasks template
 * emits; `[data-bakers-tab-body]` is the hull the team screen's tab controller
 * renders under it. A screen with either has a tab row, so both are asked.
 */
const TAB_ROW = '[data-tabs], [data-bakers-tab-body]';

Then('a tab row is present', async ({ page }) => {
  expect(await page.locator(TAB_ROW).count()).toBeGreaterThan(0);
});

// ---------------------------------------------------------------------------
// The handoff stream is gone; its detector stays for the negative.
// ---------------------------------------------------------------------------

/** The handoff stream — `bb_theme:collapsible`, inside the body. */
function handoffStream(page: Page): Locator {
  return page.locator('[data-canvas-region="main"] details.collapsible');
}

// A long description is clamped behind Show more; the toggle exists only
// while the clamped text overflows.
When('I expand the description', async ({ page }) => {
  const main = page.locator('[data-canvas-region="main"]');
  await main.getByRole('button', { name: 'Show more' }).click();
  await expect(main.getByRole('button', { name: 'Show less' })).toHaveAttribute('aria-expanded', 'true');
});

// No block of the body is a collapsible handoff stream.
Then('no handoff stream is shown', async ({ page }) => {
  await expect(handoffStream(page)).toHaveCount(0);
});

// ---------------------------------------------------------------------------
// The sticky inspector (AC 9).
//
// THE CRITERION NO OTHER SCENARIO IN THIS SUITE CAN STAND IN FOR, and the
// reason the defect it guards survived six contract suites, 980 PHPUnit tests
// and 31 browser scenarios: `position: sticky` only does anything when the
// element's CONTAINING BLOCK is taller than the element, and nothing on the
// seeded world is tall enough to scroll past the inspector — BB-142 carries
// 577 characters of handoff across three comments and every other ticket
// carries none. A class-list assertion cannot see this at all: the markup
// declared `sticky top-0` the whole time it did not stick.
//
// So the subject has to be MANUFACTURED (a body taller than the viewport) and
// the claim has to be GEOMETRIC (the aside's `top` after scrolling). Both
// halves of the criterion are asserted here, because they pull against each
// other: the fix for "it does not stick" is a taller containing block, and the
// wrong fix for it — an `overflow` anywhere on the chain — is exactly what
// would re-break "a picker opened at its bottom is not clipped" (D3/D12,
// BB-332 R9).
// ---------------------------------------------------------------------------

/** The inspector itself — `bb_theme:inspector`'s <aside>, inside its cell. */
const INSPECTOR_ASIDE = '[data-canvas-region="inspector"] .inspector';

/**
 * The title of the manufactured tall ticket. Read back rather than assumed:
 * `identifier` is computed from the project key and a per-project counter, so
 * the fixture cannot name the ticket it is about to create.
 */
const TALL_TICKET_TITLE = 'A ticket whose body is taller than the viewport';

let tallTicketIdentifier: string | null = null;

/**
 * A ticket whose rendered body is several viewports tall.
 *
 * Create-if-absent, like the foreign-workspace fixture above, so it is
 * idempotent within a run and reproducible from a fresh
 * `ddev init --provider recipe-test` world: it needs only the seeded `bakers.build`
 * project and adds everything else itself. 200 paragraphs is not a round
 * number chosen for looks — it renders about 10,500px of main column at the
 * suite's 1280x720 viewport, which leaves the scroll of this scenario well
 * inside the grid row rather than at its very end, where sticky legitimately
 * releases.
 */
Given('the workspace has a ticket whose body is taller than the viewport', async () => {
  const snippet = [
    '$etm = \\Drupal::entityTypeManager();',
    '$ts = $etm->getStorage("bb_ticket");',
    `$t = current($ts->loadByProperties(["title" => "${TALL_TICKET_TITLE}"]));`,
    'if (!$t) {',
    '$p = current($etm->getStorage("bb_project")->loadByProperties(["key" => "BB"]));',
    'if (!$p) { print "NO_PROJECT"; return; }',
    '$body = str_repeat("A paragraph of handoff prose, repeated so that this body is taller than any viewport this suite runs in.\\n\\n", 200);',
    `$t = $ts->create(["project_id" => $p->id(), "title" => "${TALL_TICKET_TITLE}", "workflow" => "bb_work", "state" => "working", "description" => ["value" => $body, "format" => "bb_rich"]]);`,
    '$t->save();',
    '}',
    'print $t->get("identifier")->value;',
  ].join(' ');
  const identifier = php(snippet).split('\n').pop()?.trim();
  if (!identifier || identifier === 'NO_PROJECT') {
    throw new Error(`The tall-ticket fixture did not settle: "${identifier}".`);
  }
  tallTicketIdentifier = identifier;
});

When('I visit that tall ticket', async ({ page }) => {
  if (tallTicketIdentifier === null) {
    throw new Error('No tall ticket has been created in this scenario.');
  }
  await page.goto(ticketUrl(tallTicketIdentifier));
  await markDocument(page);
});

// NON-VACUITY, first half. Sticky is inert on a page that cannot scroll, so a
// scenario that never established a tall subject would pass against a broken
// rail without ever moving.
Then('the main region is at least {int} pixels tall', async ({ page }, minimum: number) => {
  const box = await page.locator('[data-canvas-region="main"]').boundingBox();
  expect(box, 'the canvas has a main region').not.toBeNull();
  expect(
    box!.height,
    `the main region is ${Math.round(box!.height)}px tall — the fixture did not produce a scrollable body`,
  ).toBeGreaterThanOrEqual(minimum);
});

/**
 * The other half of AC 9, and the half that already passed: the inspector is
 * not a scroll container and no ancestor of it establishes one either.
 *
 * Asserted as a WALK rather than as a single computed style, because every
 * property named here creates a containing block or a clipping context for the
 * absolutely positioned picker panels a `meta_row` opens, and any one of them
 * anywhere on the chain would clip a picker opened at the inspector's bottom
 * edge. The walk reports the offending node and the offending declaration, so
 * a failure names the ancestor instead of sending the next reader to the
 * DOM inspector.
 *
 * IT IS A PROXY, AND THE DIRECT MEASUREMENT IS NOT EXPRESSIBLE HERE. The
 * sharper assertion — open the bottom-most picker and measure its panel's
 * bounding box against the viewport — needs a panel in the DOM, and on this
 * delivery there is none to measure: every picker is rendered INERT and closed
 * (`open: false`, no form, no route, no submit handler), so nothing a test can
 * click produces one. The proxy asserts the precondition instead, which is the
 * only observable form until the write layer lands; that ticket is where the
 * measurement belongs, and it is the ticket that will have something to
 * measure.
 *
 * THE WALK REACHES `<html>`, NOT ONLY `<body>` (BB-414, second review gate).
 * It used to stop at the body, so an `overflow: hidden` or a `transform` on the
 * root element — the single most common way a theme clips a whole page — was
 * the one clipping context this assertion could not see, which is a hole in
 * exactly the direction the proxy exists to cover.
 */
Then('nothing between the inspector and the document clips it', async ({ page }) => {
  const offenders = await page.locator(INSPECTOR_ASIDE).evaluate((node: Element) => {
    const found: string[] = [];
    let current: Element | null = node;
    while (current !== null) {
      const style = getComputedStyle(current);
      const reasons: string[] = [];
      if (style.overflowX !== 'visible' || style.overflowY !== 'visible') {
        reasons.push(`overflow: ${style.overflowX} / ${style.overflowY}`);
      }
      if (style.contain !== 'none') {
        reasons.push(`contain: ${style.contain}`);
      }
      if (style.transform !== 'none') {
        reasons.push(`transform: ${style.transform}`);
      }
      if (style.clipPath !== 'none') {
        reasons.push(`clip-path: ${style.clipPath}`);
      }
      if (style.filter !== 'none') {
        reasons.push(`filter: ${style.filter}`);
      }
      if (reasons.length > 0) {
        found.push(
          `<${current.tagName.toLowerCase()} class="${current.getAttribute('class') ?? ''}"> — ${reasons.join('; ')}`,
        );
      }
      current = current === document.documentElement ? null : current.parentElement;
    }
    return found;
  });
  expect(
    offenders,
    'a picker opened at the inspector\'s bottom edge cannot escape any of these (D3/D12, BB-332 R9)',
  ).toEqual([]);
});

/** The scroll offset before the last `I scroll down` step, for non-vacuity. */
let scrollOffsetBefore = 0;

When('I scroll down {int} pixels', async ({ page }, pixels: number) => {
  scrollOffsetBefore = await page.evaluate(() => window.scrollY);
  await page.evaluate((amount) => window.scrollBy(0, amount), pixels);
  // One frame, so the sticky offset the assertions read is the settled one.
  await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => done(null))));
});

// NON-VACUITY, second half. `window.scrollBy` on a document that cannot scroll
// is a silent no-op, and every geometric claim below would then be trivially
// true of a page that never moved.
Then('the page really scrolled at least {int} pixels', async ({ page }, pixels: number) => {
  const now = await page.evaluate(() => window.scrollY);
  expect(
    now - scrollOffsetBefore,
    `the document moved from y=${scrollOffsetBefore} to y=${now}`,
  ).toBeGreaterThanOrEqual(pixels);
});

// THE NEGATIVE CONTROL for the geometry, in the same scenario and against the
// same scroll: a region that is NOT sticky must have gone off the top. Without
// it, "the inspector's top is 0" would pass just as happily against a page that
// reported stale rectangles.
Then('the main region has scrolled off the top', async ({ page }) => {
  const top = await page
    .locator('[data-canvas-region="main"]')
    .evaluate((node: Element) => node.getBoundingClientRect().top);
  expect(top, `the main region's top is ${Math.round(top)} — it did not move`).toBeLessThan(-100);
});

// THE ASSERTION THAT CONVICTS. Before BB-414 fixed the containing block this
// read -1263 against a 1500px scroll: the cell carried `self-start` and so was
// exactly as tall as the aside (644.375px each), leaving sticky zero travel
// range, and the rail scrolled clean out of view while its class list still
// said `sticky top-0`.
Then('the inspector is still held at the top of the viewport', async ({ page }) => {
  const geometry = await page.locator(INSPECTOR_ASIDE).evaluate((node: Element) => {
    const cell = node.closest('[data-canvas-region="inspector"]');
    return {
      top: node.getBoundingClientRect().top,
      asideHeight: node.getBoundingClientRect().height,
      cellHeight: cell === null ? 0 : cell.getBoundingClientRect().height,
      scrollY: window.scrollY,
    };
  });
  const travel = Math.round(geometry.cellHeight - geometry.asideHeight);
  const why =
    `the inspector's top is ${Math.round(geometry.top)} at y=${Math.round(geometry.scrollY)}. ` +
    `Its containing block is ${Math.round(geometry.cellHeight)}px tall and the aside is ` +
    `${Math.round(geometry.asideHeight)}px, so sticky has ${travel}px of travel range` +
    (travel <= 0 ? ' — which is why it is inert.' : '.');
  expect(geometry.top, why).toBeGreaterThanOrEqual(-1);
  expect(geometry.top, why).toBeLessThanOrEqual(2);
});

// ---------------------------------------------------------------------------
// Tenancy (AC 10, plan Task 8).
// ---------------------------------------------------------------------------

/**
 * The foreign-workspace fixture, and the reason it is drush and not seed
 * content.
 *
 * `recipes/bb_e2e/content/bb_workspace/` ships the second workspace
 * (`other`) DELIBERATELY EMPTY — it owns no group, no project and no ticket and
 * nobody is a member of it, because its shipped job is to be the wrong slug in
 * `/other/ticket/BB-142`. That covers the 404 half of this criterion and
 * nothing else: with no member and no ticket of its own, the 403 half — an
 * account that may see a workspace and is refused another one — has no subject.
 *
 * So this step supplies the missing subject and states it as a precondition
 * rather than inheriting it. It is create-if-absent throughout, so it is
 * idempotent within a run and reproducible from a fresh
 * `ddev init --provider recipe-test` world: everything it needs is the shipped
 * `other` workspace, and everything it adds it adds itself.
 */
Given('the other workspace has a project, a ticket and a member', async () => {
  const snippet = [
    '$etm = \\Drupal::entityTypeManager();',
    '$ws = current($etm->getStorage("bb_workspace")->loadByProperties(["slug" => "other"]));',
    'if (!$ws) { print "NO_WORKSPACE"; return; }',
    '$gs = $etm->getStorage("bb_group");',
    '$g = current($gs->loadByProperties(["name" => "other crew"]));',
    'if (!$g) { $g = $gs->create(["name" => "other crew", "workspace_id" => $ws->id()]); $g->save(); }',
    // BB-462 D4/D5: project visibility comes from `teams`, not from the
    // workspace membership below — a project fixture with no team is
    // invisible to anyone but a workspace `lead`. This fixture needs
    // `south-contributor` to see the project through TEAM membership instead.
    '$tms = $etm->getStorage("bb_team");',
    '$tm = current($tms->loadByProperties(["name" => "other crew team"]));',
    'if (!$tm) { $tm = $tms->create(["name" => "other crew team", "workspace_id" => $ws->id()]); $tm->save(); }',
    '$ps = $etm->getStorage("bb_project");',
    '$p = current($ps->loadByProperties(["key" => "OTHER"]));',
    'if (!$p) { $p = $ps->create(["name" => "other project", "key" => "OTHER", "group_id" => $g->id(), "teams" => [$tm->id()]]); $p->save(); }',
    '$ts = $etm->getStorage("bb_ticket");',
    '$t = current($ts->loadByProperties(["identifier" => "OTHER-1"]));',
    'if (!$t) { $t = $ts->create(["project_id" => $p->id(), "title" => "Foreign workspace ticket", "workflow" => "bb_work", "state" => "working", "description" => ["value" => "A ticket that belongs to the other workspace.", "format" => "bb_rich"]]); $t->save(); }',
    '$us = $etm->getStorage("user");',
    '$u = current($us->loadByProperties(["name" => "south-contributor"]));',
    'if (!$u) { $u = $us->create(["name" => "south-contributor", "mail" => "south-contributor@example.test", "status" => 1]); $u->save(); }',
    // BB-462 D1: the implicit `member` rank grants nothing, so this
    // account needs the explicit `contributor` floor to reach anything at
    // all — the "ordinary member" this fixture models used to get that for
    // free.
    '$m = \\Drupal\\og\\Og::getMembership($ws, $u, \\Drupal\\og\\OgMembershipInterface::ALL_STATES) ?: \\Drupal\\og\\Og::createMembership($ws, $u);',
    '$m->setState("active");',
    '$m->setRoles([$etm->getStorage("og_role")->load("bb_workspace-bb_workspace-contributor")]);',
    '$m->save();',
    '$tmm = \\Drupal\\og\\Og::getMembership($tm, $u, \\Drupal\\og\\OgMembershipInterface::ALL_STATES) ?: \\Drupal\\og\\Og::createMembership($tm, $u);',
    '$tmm->setState("active");',
    '$tmm->save();',
    'print $t->get("identifier")->value;',
  ].join(' ');
  const identifier = php(snippet).split('\n').pop()?.trim();
  if (identifier !== 'OTHER-1') {
    throw new Error(`The foreign-workspace fixture did not settle: "${identifier}".`);
  }
});

/**
 * The HTTP status of the last requested ticket page.
 *
 * Module-level because a playwright-bdd step cannot hand state to the next one.
 * Safe because it is reset by the requesting step, so two requests in one
 * scenario each report their own, independent of how many workers the run uses.
 */
let lastStatus: number | null = null;

// `page.goto` is used rather than `request.get`, and that is the point: the
// refusal has to be what a BROWSER carrying this account's session receives, on
// the same path a link would take. An API request would answer a different
// question.
When(
  'I request the ticket {string} in the workspace {string}',
  async ({ page }, identifier: string, slug: string) => {
    lastStatus = null;
    const response = await page.goto(`/${slug}/ticket/${identifier}`);
    if (response === null) {
      throw new Error('The navigation produced no response.');
    }
    lastStatus = response.status();
  },
);

Then('the response status is {int}', async ({}, expected: number) => {
  expect(lastStatus).toBe(expected);
});

const MAIN_REGION = '[data-canvas-region="main"]';

Then('the inspector region holds exactly one inspector', async ({ page }) => {
  await expect(
    page.locator('[data-canvas-region="inspector"] [data-component-id="bb_theme:inspector"]'),
  ).toHaveCount(1);
});

/** The Runs heading, which goes with the trail it labels. */
function runHistoryHeading(page: Page) {
  return page.locator(MAIN_REGION).getByRole('heading', { name: 'Runs', exact: true });
}

// "At least": ticket-detail-tabs.feature adds runs to the same seeded ticket on a parallel worker.
Then('the runs overview counts at least {int} earlier run(s) and links the {int} newest', async ({ page }, earlier: number, newest: number) => {
  await expect(runHistoryHeading(page)).toBeVisible();
  const steps = page.locator(MAIN_REGION).getByRole('list', { name: 'Newest runs' }).getByRole('listitem');
  await expect(steps).toHaveCount(newest + 1);
  await expect(steps.first()).toContainText(/\+\d+ earlier/);
  const counted = Number((await steps.first().textContent())?.match(/\+(\d+) earlier/)?.[1]);
  expect(counted).toBeGreaterThanOrEqual(earlier);
  for (let i = 1; i <= newest; i++) {
    await expect(steps.nth(i).locator('a[href*="/run/"]')).toHaveCount(1);
  }
});

// A reader who may view runs sees the Runs heading with "No runs yet".
Then('the run history shows no runs', async ({ page }) => {
  await expect(page.locator(MAIN_REGION).getByText('No runs yet', { exact: true })).toBeVisible();
  await expect(page.locator(MAIN_REGION).getByRole('list', { name: 'Newest runs' })).toHaveCount(0);
});

// ---------------------------------------------------------------------------
// The page header names the ticket's state in words.
// ---------------------------------------------------------------------------

Then('the page header names the state of ticket {string}', async ({ page }, identifier: string) => {
  const state = php(
    'print (($e = current(\\Drupal::entityTypeManager()->getStorage("bb_ticket")' +
      `->loadByProperties(["identifier" => "${safe(identifier)}"]))) ? $e->getState()->getLabel() : "");`,
  );
  expect(state, `ticket ${identifier} has no state`).not.toBe('');
  // The state is one of the sub-line's badges.
  await expect(page.locator(SUBLINE).locator('[data-badge-label]').getByText(state, { exact: true })).toHaveCount(1);
});

// ---------------------------------------------------------------------------
// The page header: the creator's age (AC 10) and a long title (AC 9).
// ---------------------------------------------------------------------------

const SUBLINE = '#page-header-description';

Then(
  'the page header names the creator of ticket {string} and how long ago it was created',
  async ({ page }, identifier: string) => {
    const creator = php(
      'print (($e = current(\\Drupal::entityTypeManager()->getStorage("bb_ticket")' +
        `->loadByProperties(["identifier" => "${safe(identifier)}"]))) && ($o = $e->get("owner_user_id")->entity)) ? $o->getDisplayName() : "";`,
    );
    expect(creator, `ticket ${identifier} has no creator`).not.toBe('');
    const name = creator.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    await expect(page.locator(SUBLINE)).toContainText(new RegExp(`created by ${name} · \\d+ \\w+ ago`));
  },
);

Then('the age in the page header shows its exact date on hover', async ({ page }) => {
  // The age closes the sub-line; a runs summary badge before it has its own time.
  const age = page.locator(`${SUBLINE} time`).last();
  await expect(age).toHaveText(/^\d+ \w+ ago$/);
  await expect(age).toHaveAttribute('datetime', /^\d{4}-\d{2}-\d{2}T/);
  await expect(age).toHaveAttribute('title', /\d{4}, \d{2}:\d{2}/);
});

Given('a disposable ticket titled {string}', async ({ page }, title: string) => {
  createDisposableTicket(page, 'bb_work', 'working', null, title);
});

// Sub-tickets in the main area, closed ones included.
Given('the disposable ticket has an open and a closed sub-ticket', async ({ page }) => {
  const { ticket } = subject(page);
  const output = php(
    '$r = \\Drupal::service("entity.repository"); $ts = \\Drupal::entityTypeManager()->getStorage("bb_ticket");' +
      `$parent = $r->loadEntityByUuid("bb_ticket", "${ticket}"); $uuids = [];` +
      'foreach (["open" => "working", "closed" => "done"] as $kind => $state) {' +
      '$c = $ts->create(["project_id" => $parent->get("project_id")->target_id, "title" => "Sub-ticket " . $kind . " " . $parent->getIdentifier(), "workflow" => "bb_work", "state" => $state, "parent_id" => $parent->id()]);' +
      '$c->save(); $uuids[] = $c->uuid(); }' +
      'print "UUIDS:" . implode(",", $uuids);',
  );
  const uuids = output.split('UUIDS:').pop()?.split(',') ?? [];
  expect(uuids, `The sub-tickets did not settle: "${output}".`).toHaveLength(2);
  subTickets.set(page, uuids);
  Drush.exec('search-api:index bb_tickets');
});

Then('the main area shows {string} with {string}', async ({ page }, heading: string, progress: string) => {
  const zone = page.locator(`${MAIN_REGION} section`).filter({ has: page.getByRole('heading', { name: heading, exact: true }) });
  await expect(zone).toContainText(progress);
});

Then('the page offers no {string} link', async ({ page }, name: string) => {
  await expect(page.locator(MAIN_REGION).getByRole('link', { name, exact: true })).toHaveCount(0);
  await expect(page.locator(LINKS).getByRole('link', { name, exact: true })).toHaveCount(0);
});

Then('the Sub-tickets table lists the open and the closed sub-ticket', async ({ page }) => {
  const { identifier } = subject(page);
  const rows = page.locator(`${MAIN_REGION} [data-component-id="bb_theme:table"] tr[data-table-row]`);
  await expect(rows.filter({ hasText: `Sub-ticket open ${identifier}` })).toHaveCount(1);
  await expect(rows.filter({ hasText: `Sub-ticket closed ${identifier}` })).toHaveCount(1);
  await expect(rows).toHaveCount(2);
});

// As text: no element inside the heading, and nothing the title carries ran.
Then('the page heading shows the whole title of the disposable ticket as text, also on hover', async ({ page }) => {
  const { title } = subject(page);
  const heading = page.getByRole('heading', { level: 1 });
  await expect(heading).toHaveText(title);
  await expect(heading).toHaveAttribute('title', title);
  await expect(heading.locator('*')).toHaveCount(0);
  expect(await page.evaluate(() => (window as unknown as { __bbXss?: number }).__bbXss)).toBeUndefined();
});

// ---------------------------------------------------------------------------
// Data formats: the report source.
// ---------------------------------------------------------------------------

Then('every report row names its source before its counts', async ({ page }) => {
  const rows = page.locator(`${LINKS} .link-report-row`);
  const count = await rows.count();
  expect(count, 'the band shows no report row').toBeGreaterThan(0);
  for (let i = 0; i < count; i++) {
    const source = rows.nth(i).locator('.link-report-row__title');
    await expect(source, 'a report row names no source').not.toHaveText('');
    const leads = await source.evaluate(
      (title, counts) => Boolean(counts && title.compareDocumentPosition(counts) & Node.DOCUMENT_POSITION_FOLLOWING),
      await rows.nth(i).locator('.link-report-row__counts').elementHandle(),
    );
    expect(leads, 'the counts come before the source').toBe(true);
  }
});

// ---------------------------------------------------------------------------
// The ticket tabs: Overview, Testing, Comments, Runs, Activity. A tab label may carry a
// count ("Comments 3"); the steps name a tab by its label alone.
// ---------------------------------------------------------------------------

/** The primary tab row of the page header. */
function ticketTabs(page: Page): Locator {
  return page.locator(PAGE_HEADER_ISLAND).locator('[data-tabs]').first().getByRole('link');
}

/** The tab whose label is `label`, with or without a count after it. */
function ticketTab(page: Page, label: string): Locator {
  return ticketTabs(page).filter({ hasText: new RegExp(`^\\s*${label}(\\s*\\d+)?\\s*$`) });
}

Then('the ticket tabs are {string}', async ({ page }, labels: string) => {
  const texts = await ticketTabs(page).allInnerTexts();
  expect(texts.map((text) => text.replace(/\s*\d+\s*$/, '').trim())).toEqual(labels.split(',').map((l) => l.trim()));
});

When('I follow the ticket tab {string}', async ({ page }, label: string) => {
  await ticketTab(page, label).click();
  // The content island swaps the page in place; the tab turning current is the arrival.
  await expect(ticketTab(page, label)).toHaveAttribute('aria-current', /page|true/, { timeout: 10000 });
});

Then('the ticket tab {string} is current', async ({ page }, label: string) => {
  await expect(ticketTab(page, label)).toHaveAttribute('aria-current', /page|true/);
});

Given('I visit the ticket {string} tab {string}', async ({ page }, identifier: string, suffix: string) => {
  await page.goto(`${ticketUrl(identifier)}/${suffix}`);
  await markDocument(page);
});

When(
  'I request the ticket {string} tab {string} in the workspace {string}',
  async ({ page }, identifier: string, suffix: string, slug: string) => {
    lastStatus = null;
    const response = await page.goto(`/${slug}/ticket/${identifier}/${suffix}`);
    if (response === null) {
      throw new Error('The navigation produced no response.');
    }
    lastStatus = response.status();
  },
);

// The tab's filter row and the rows it narrows.

const TAB_MAIN = '[data-canvas-region="main"]';

/** The rows a tab lists, by what they are. */
const LISTED: Record<string, string> = {
  comments: `${TAB_MAIN} [data-component-id="bb_theme:event"]`,
  activities: `${TAB_MAIN} [data-component-id="bb_theme:event"]`,
  runs: `${TAB_MAIN} tr[data-table-row]`,
};

function listed(page: Page, kind: string): Locator {
  const selector = LISTED[kind];
  if (!selector) {
    throw new Error(`No listed rows called "${kind}".`);
  }
  return page.locator(selector);
}

function filterLinks(page: Page): Locator {
  return page.locator(`${TAB_MAIN} [data-segmented-control]`).first().getByRole('link');
}

/** The count a position's label ends with: "Spec 2" counts 2. */
async function countOf(link: Locator): Promise<number> {
  const match = (await link.innerText()).trim().match(/(\d+)$/);
  return match ? Number(match[1]) : 0;
}

/** The label a scenario picked last, by page. */
const picked = new WeakMap<Page, string>();

Then('the filter offers {string}', async ({ page }, labels: string) => {
  const texts = await filterLinks(page).allInnerTexts();
  expect(texts.map((text) => text.replace(/\s*\d+\s*$/, '').trim())).toEqual(labels.split(',').map((l) => l.trim()));
});

Then("the filter's {string} count equals the listed {word}", async ({ page }, label: string, kind: string) => {
  const link = filterLinks(page).filter({ hasText: new RegExp(`^\\s*${label}(\\s*\\d+)?\\s*$`) });
  await expect(listed(page, kind)).toHaveCount(await countOf(link));
});

When('I pick the filter position after {string}', async ({ page }, label: string) => {
  const links = filterLinks(page);
  const texts = await links.allInnerTexts();
  const index = texts.findIndex((text) => text.replace(/\s*\d+\s*$/, '').trim() === label);
  expect(index, `The filter offers no "${label}" position, or nothing after it`).toBeLessThan(texts.length - 1);
  picked.set(page, texts[index + 1].replace(/\s*\d+\s*$/, '').trim());
  await links.nth(index + 1).click();
  await page.waitForLoadState('load');
});

When('I pick the filter position {string}', async ({ page }, label: string) => {
  picked.set(page, label);
  await filterLinks(page).filter({ hasText: new RegExp(`^\\s*${label}(\\s*\\d+)?\\s*$`) }).click();
  await page.waitForLoadState('load');
});

function pickedLink(page: Page): Locator {
  const label = picked.get(page);
  if (label === undefined) {
    // A deep link names its position in the address; the current link is it.
    return filterLinks(page).and(page.locator('[aria-current="page"]'));
  }
  return filterLinks(page).filter({ hasText: new RegExp(`^\\s*${label}(\\s*\\d+)?\\s*$`) });
}

Then('the picked position is current', async ({ page }) => {
  await expect(pickedLink(page)).toHaveAttribute('aria-current', 'page');
});

Then("the picked position's count equals the listed {word}", async ({ page }, kind: string) => {
  const link = pickedLink(page);
  await expect(link).toHaveAttribute('aria-current', 'page');
  await expect(listed(page, kind)).toHaveCount(await countOf(link));
});

// The order menu.

const remembered = new WeakMap<Page, string[]>();

When('I remember the listed comments', async ({ page }) => {
  remembered.set(page, await listed(page, 'comments').allInnerTexts());
});

When('I pick the order {string}', async ({ page }, label: string) => {
  const href = await page.locator(`${TAB_MAIN} [data-action-menu]`).first()
    .getByRole('menuitem', { name: label, exact: true, includeHidden: true }).getAttribute('href');
  expect(href, `The order menu offers no "${label}"`).not.toBeNull();
  await page.goto(href as string);
});

Then('the listed comments are the remembered ones reversed', async ({ page }) => {
  const before = remembered.get(page) ?? [];
  expect(before.length, 'No comments were remembered').toBeGreaterThan(1);
  expect(await listed(page, 'comments').allInnerTexts()).toEqual([...before].reverse());
});

// The runs table.

Then('the runs table has the columns {string}', async ({ page }, labels: string) => {
  const headers = (await page.locator(`${TAB_MAIN} thead th`).allInnerTexts()).map((text) => text.trim()).filter((text) => text !== '');
  expect(headers).toEqual(labels.split(',').map((l) => l.trim()));
});

/** The runs a scenario made, by page, for cleanup. */
const madeRuns = new WeakMap<Page, string[]>();

/** Makes a run of the ticket from a PHP array body of its values. */
function makeRun(page: Page, identifier: string, values: string): void {
  const id = php(
    `$t = current(\\Drupal::entityTypeManager()->getStorage("bb_ticket")->loadByProperties(["identifier" => "${safe(identifier)}"]));` +
      ` $r = \\Drupal::entityTypeManager()->getStorage("bb_run")->create(["ticket_id" => $t->id(), ${values}]);` +
      ' $r->save(); print $r->id();',
  );
  expect(id).toMatch(/^\d+$/);
  madeRuns.set(page, [...(madeRuns.get(page) ?? []), id]);
}

Given('a run of ticket {string} that failed with {string}', async ({ page }, identifier: string, line: string) => {
  makeRun(page, identifier, `"state" => "failed", "error_log" => "${safe(line)}"`);
});

Given('a running run of ticket {string} that started in {string}', async ({ page }, identifier: string, step: string) => {
  makeRun(page, identifier, `"state" => "running", "state_at_start" => "${safe(step)}", "started_at" => time()`);
});

/** The comments a scenario made, by page, for cleanup. */
const madeComments = new WeakMap<Page, string[]>();

Given('ticket {string} has the plan {string} replaced by {string}', async ({ page }, identifier: string, older: string, newer: string) => {
  const ids = php(
    `$s = \\Drupal::entityTypeManager()->getStorage("bb_comment");` +
      ` $t = current(\\Drupal::entityTypeManager()->getStorage("bb_ticket")->loadByProperties(["identifier" => "${safe(identifier)}"]));` +
      ' $a = user_load_by_name("north-lead"); $ids = [];' +
      ` foreach (["${safe(older)}", "${safe(newer)}"] as $text) {` +
      ' $c = $s->create(["ticket_id" => $t->id(), "author" => $a->id(), "type" => "plan", "body" => ["value" => $text, "format" => "bb_rich"], "replaces" => end($ids) ?: NULL]);' +
      ' $c->save(); $ids[] = $c->id(); } print implode(",", $ids);',
  );
  expect(ids).toMatch(/^\d+,\d+$/);
  madeComments.set(page, ids.split(','));
});

/** The listed replaced comment with this text, which is hidden while the entry is closed. */
function replacedComment(page: Page, text: string): Locator {
  return listed(page, 'comments').filter({ has: page.getByText('Replaced', { exact: true }), hasText: text });
}

Then('the replaced comment {string} is closed and shows {string}, {string} and its time', async ({ page }, text: string, author: string, type: string) => {
  const entry = replacedComment(page, text);
  await expect(entry).toHaveCount(1);
  await expect(entry.getByText(author).first()).toBeVisible();
  await expect(entry.getByText(type, { exact: true })).toBeVisible();
  await expect(entry.locator('time')).toBeVisible();
  await expect(entry.getByText(text)).toBeHidden();
});

Then('the replaced comment {string} is open', async ({ page }, text: string) => {
  await expect(replacedComment(page, text).getByText(text)).toBeVisible();
});

When('I open the replaced comment {string} by mouse', async ({ page }, text: string) => {
  await replacedComment(page, text).locator('summary').click();
});

When('I close and open the replaced comment {string} by keyboard', async ({ page }, text: string) => {
  const entry = replacedComment(page, text);
  await entry.locator('summary').focus();
  await page.keyboard.press('Enter');
  await expect(entry.locator('details')).not.toHaveAttribute('open');
  await page.keyboard.press('Enter');
});

When('I follow the newer version of the replaced comment {string}', async ({ page }, text: string) => {
  await replacedComment(page, text).getByRole('link', { name: 'Newer version', exact: true }).click();
  await page.waitForURL(/\/comment\//);
});

After({ tags: '@feature:ticket-detail-tabs' }, async ({ page }) => {
  const comments = madeComments.get(page) ?? [];
  madeComments.delete(page);
  for (const id of comments) {
    php(`$c = \\Drupal::entityTypeManager()->getStorage("bb_comment")->load(${Number(id)}); if ($c) { $c->delete(); }`);
  }
  const ids = madeRuns.get(page) ?? [];
  madeRuns.delete(page);
  for (const id of ids) {
    php(`$r = \\Drupal::entityTypeManager()->getStorage("bb_run")->load(${Number(id)}); if ($r) { $r->delete(); }`);
  }
});

Then('the running run row reads {string} and offers {string}', async ({ page }, step: string, action: string) => {
  const row = page.locator(`${TAB_MAIN} tr[data-table-row]`).filter({ hasText: 'Running' }).first();
  await expect(row).toContainText(step);
  await expect(row.getByRole('link', { name: action, exact: true })).toHaveCount(1);
  const other = action === 'Cancel run' ? 'Open run' : 'Cancel run';
  await expect(row.getByRole('link', { name: other, exact: true })).toHaveCount(0);
});

Then('a run row carries the detail line {string}', async ({ page }, line: string) => {
  await expect(page.locator(`${TAB_MAIN} tr[data-table-row-detail]`).filter({ hasText: line })).toHaveCount(1);
});

// The activity's day headings.

Then('the listed activity sits under a day heading', async ({ page }) => {
  await expect(listed(page, 'activities').first()).toBeVisible();
  const heading = page.locator(TAB_MAIN).getByRole('heading', { level: 2 }).first();
  await expect(heading).toHaveText(/^\s*(Today|Yesterday|\d{1,2} [A-Z][a-z]{2}( \d{4})?)\s*$/);
});

Then('every listed activity shows its clock time and no ticket', async ({ page }) => {
  const rows = listed(page, 'activities');
  await expect(rows.first()).toBeVisible();
  for (const time of await rows.locator('time').allInnerTexts()) {
    expect(time.trim()).toMatch(/^\d{2}:\d{2}$/);
  }
  await expect(rows.getByText(/^\s*BB-\d+\s*$/)).toHaveCount(0);
});

Then('the page header offers no Edit', async ({ page }) => {
  await expect(page.locator(PAGE_HEADER_ISLAND)).toBeVisible();
  await expect(page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Edit', exact: true })).toHaveCount(0);
  await expect(page.locator(PAGE_HEADER_ISLAND).getByRole('button', { name: 'Edit', exact: true })).toHaveCount(0);
});

Then('the ticket tab {string} shows its count apart from the label', async ({ page }, label: string) => {
  await expect(ticketTab(page, label).locator('span').filter({ hasText: /^\d+$/ })).toHaveCount(1);
});

Then('the filter shows each count apart from its label', async ({ page }) => {
  const links = filterLinks(page);
  const total = await links.count();
  expect(total).toBeGreaterThan(0);
  await expect(links.locator('span').filter({ hasText: /^\d+$/ })).toHaveCount(total);
});

Then('every listed comment leads to its comment and offers no Delete', async ({ page }) => {
  const rows = listed(page, 'comments');
  await expect(rows.first()).toBeVisible();
  await expect(page.locator(TAB_MAIN).getByRole('button', { name: 'Delete' })).toHaveCount(0);
  await expect(page.locator(TAB_MAIN).getByRole('link', { name: 'Delete' })).toHaveCount(0);
  const count = await rows.count();
  await expect(rows.locator('a[aria-label^="Open "][href*="/comment/"]')).toHaveCount(count);
});

When('I open the first listed comment', async ({ page }) => {
  await listed(page, 'comments').first().locator('a[aria-label^="Open "]').click();
  await page.waitForURL(/\/comment\//);
});
