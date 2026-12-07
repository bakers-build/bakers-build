// The collapse toggle must remain clickable after the first click. Presence
// is not the assertion: the broken rail leaves the button in the DOM and
// reported visible, with the workspace avatar swallowing the hit test.
import { When, Then } from '../../bdd.fixtures';
import { expect, type Locator, type Page } from '@playwright/test';
import { php } from '../../support/drush';

const RAIL = '[data-sidebar]';
const TOGGLE = '[data-sidebar-toggle]';
const SWITCHER = '[data-account-switcher]';

function workspaceScreenPath(): string {
  const slug = php(
    '$storage = \\Drupal::entityTypeManager()->getStorage("bb_workspace");' +
      '$bakers = current($storage->loadByProperties(["slug" => "bakers"]));' +
      '$w = $bakers ?: current($storage->loadMultiple());' +
      'print $w ? $w->get("slug")->value : "";',
  );
  if (!slug) {
    throw new Error('No bb_workspace exists in this world.');
  }
  return `/${slug}/tickets`;
}

function rail(page: Page): Locator {
  return page.locator(RAIL).first();
}

function toggle(page: Page): Locator {
  return page.locator(TOGGLE).first();
}

When('I open a themed workspace screen with the rail expanded', async ({ page }) => {
  await page.addInitScript(() => {
    try {
      localStorage.removeItem('bakers.sidebar');
      localStorage.removeItem('_x_bakers.sidebar');
    } catch {
      // Private mode can throw; the server-rendered rail is expanded anyway.
    }
  });
  const response = await page.goto(workspaceScreenPath());
  expect(response?.status() ?? 0, 'The workspace screen did not render').toBeLessThan(400);
  await page.waitForLoadState('networkidle');
  await expect(rail(page), 'The application shell did not render a navigation rail').toBeVisible();
  await expect(toggle(page)).toHaveAttribute('aria-expanded', 'true');
});

When('I click the collapsed rail destination {string}', async ({ page }, label: string) => {
  // Labels are display:none on the collapsed rail; the icon link stays the hit target.
  await page.locator(`${RAIL} [data-navigation] a`).filter({ hasText: label }).click({ force: true });
});

// No { force: true }: an entry scrolled under the rail head or out of reach fails the hit test.
When('I click the collapsed rail destination {string} as a user would', async ({ page }, label: string) => {
  const link = page.locator(`${RAIL} [data-navigation] a`).filter({ hasText: label }).first();
  const href = await link.getAttribute('href');
  expect(href, `Rail entry "${label}" has no href`).toBeTruthy();
  await link.click({ timeout: 8000 });
  await page.waitForURL((url) => url.pathname === new URL(href!, url).pathname);
});

Then('the collapsed rail shows no open workspace menu', async ({ page }) => {
  await expect(page.locator(`${SWITCHER} [role="menu"]`).first()).toBeHidden();
});

When('I click the sidebar collapse toggle', async ({ page }) => {
  // No { force: true }: Playwright's actionability check is the mechanism.
  // A covered toggle times out here, which is the defect.
  await toggle(page).click({ timeout: 8000 });
});

Then('the navigation rail is collapsed', async ({ page }) => {
  await expect(page.locator('html')).toHaveAttribute('data-sidebar-collapsed', '');
  const width = await rail(page).evaluate((el) => parseFloat(getComputedStyle(el).width));
  expect(width, 'Collapsed rail is still full width').toBeLessThan(80);
});

Then('the navigation rail is expanded', async ({ page }) => {
  await expect(page.locator('html')).not.toHaveAttribute('data-sidebar-collapsed');
  const width = await rail(page).evaluate((el) => parseFloat(getComputedStyle(el).width));
  expect(width, 'Expanded rail is still the collapsed width').toBeGreaterThan(120);
});

Then('the collapsed rail keeps its navigation icons', async ({ page }) => {
  const icons = page.locator(`${RAIL} [data-navigation] a svg, ${RAIL} [data-navigation] a [data-person-mark]`);
  await expect(icons.first(), 'The collapsed rail has no navigation icon or team mark').toBeVisible();
  expect(
    await icons.count(),
    'The collapsed rail must keep more than one destination as an icon or mark',
  ).toBeGreaterThan(1);
});

Then('the collapsed rail hides its disclosure chevrons', async ({ page }) => {
  const hidden = page.locator(`${RAIL} [data-collapse-hidden]`);
  expect(await hidden.count(), 'The collapsed rail has no data-collapse-hidden surfaces').toBeGreaterThan(0);
  for (const el of await hidden.all()) {
    await expect(el).toBeHidden();
  }
});

Then('the workspace switcher is independently clickable', async ({ page }) => {
  const switcher = page.locator(`${SWITCHER} [data-person-mark]`).first();
  await expect(switcher).toBeVisible();
  const toggleBox = await toggle(page).boundingBox();
  const switcherBox = await switcher.boundingBox();
  expect(toggleBox, 'The collapse toggle has no box').not.toBeNull();
  expect(switcherBox, 'The workspace switcher has no box').not.toBeNull();
  const overlap = !(
    switcherBox!.x + switcherBox!.width <= toggleBox!.x ||
    toggleBox!.x + toggleBox!.width <= switcherBox!.x ||
    switcherBox!.y + switcherBox!.height <= toggleBox!.y ||
    toggleBox!.y + toggleBox!.height <= switcherBox!.y
  );
  expect(overlap, 'The workspace switcher and the collapse toggle overlap').toBe(false);

  const toggleHit = await page.evaluate(
    ({ x, y }) => {
      const el = document.elementFromPoint(x, y);
      return el instanceof Element && el.closest('[data-sidebar-toggle]') !== null;
    },
    { x: toggleBox!.x + toggleBox!.width / 2, y: toggleBox!.y + toggleBox!.height / 2 },
  );
  expect(toggleHit, 'The collapse toggle is covered at its centre').toBe(true);

  const switcherHit = await page.evaluate(
    ({ x, y }) => {
      const el = document.elementFromPoint(x, y);
      return el instanceof Element && el.closest('[data-account-switcher]') !== null;
    },
    { x: switcherBox!.x + switcherBox!.width / 2, y: switcherBox!.y + switcherBox!.height / 2 },
  );
  expect(switcherHit, 'The workspace switcher is covered at its centre').toBe(true);
});

Then('the collapsed rail entry {string} shows an icon', async ({ page }, label: string) => {
  await expect(page.locator(`${RAIL} [data-navigation]`).getByRole('link', { name: label }).locator('svg')).toBeVisible();
});

function railDisclosure(page: Page, name: string): Locator {
  return page.locator(`${RAIL} [data-navigation] [data-navigation-toggle]`).and(page.getByRole('button', { name, exact: true }));
}

When('I toggle the rail disclosure {string}', async ({ page }, name: string) => {
  await railDisclosure(page, name).click();
});

Then('the rail disclosure {string} is expanded', async ({ page }, name: string) => {
  await expect(railDisclosure(page, name)).toHaveAttribute('aria-expanded', 'true');
});

Then('the rail disclosure {string} is collapsed', async ({ page }, name: string) => {
  await expect(railDisclosure(page, name)).toHaveAttribute('aria-expanded', 'false');
});

Then('the rail team {string} links to the team and has no sub-navigation', async ({ page }, name: string) => {
  const url = php(
    '$t = current(\\Drupal::entityTypeManager()->getStorage("bb_team")' +
      `->loadByProperties(["name" => ${JSON.stringify(name)}])); print $t ? $t->toUrl()->toString() : "";`,
  );
  expect(url, `No bb_team named "${name}"`).not.toBe('');
  const row = page.locator(`${RAIL} [data-navigation] li`).filter({ has: page.getByRole('link', { name, exact: true }) }).last();
  await expect(row.getByRole('link', { name, exact: true })).toHaveAttribute('href', url);
  await expect(row.getByRole('link', { name: 'Tickets', exact: true })).toHaveCount(0);
  await expect(railDisclosure(page, `${name} sub-navigation`)).toHaveCount(0);
});

Then('the rail heading {string} shows the {string} icon', async ({ page }, label: string, icon: string) => {
  const heading = page.locator(`${RAIL} [data-navigation]`).getByRole('button', { name: label });
  await expect(heading, `Rail heading "${label}" is missing`).toBeVisible();
  await expect(
    heading.locator(`use[href$="#${icon}"]`),
    `Rail heading "${label}" does not use icon "${icon}"`,
  ).toBeVisible();
});

// Sub-navigation of a link row (the row's own `div > a`) and every dot-menu popup.
Then('the collapsed rail shows no sub-navigation', async ({ page }) => {
  await expect(page.locator('html')).toHaveAttribute('data-sidebar-collapsed', '');
  const panels = page.locator(`${RAIL} [data-navigation] li:has(> div > a) > ul`);
  expect(await panels.count(), 'The rail has no link row with sub-navigation').toBeGreaterThan(0);
  for (const el of [...(await panels.all()), ...(await page.locator(`${RAIL} [role="menu"]`).all())]) {
    await expect(el).toBeHidden();
  }
});

// Without Alpine only the server markup and the head script act, as in the frame before Alpine runs.
When('I reload the page before Alpine starts', async ({ page }) => {
  await page.route('**/alpine.js*', (route) => route.abort());
  await page.reload();
  await page.unroute('**/alpine.js*');
});

async function storedDisclosures(page: Page): Promise<string[]> {
  return page.evaluate(() =>
    Object.keys(localStorage)
      .filter((k) => k.startsWith('bakers.nav.'))
      .sort()
      .map((k) => `${k}=${localStorage.getItem(k)}`),
  );
}

const remembered = new WeakMap<Page, string[]>();

When('I remember the stored rail disclosures', async ({ page }) => {
  remembered.set(page, await storedDisclosures(page));
});

Then('the stored rail disclosures are unchanged', async ({ page }) => {
  expect(await storedDisclosures(page)).toEqual(remembered.get(page));
});
