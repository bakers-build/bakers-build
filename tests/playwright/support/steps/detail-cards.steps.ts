// Shared steps of entity detail pages: the inspector cards (each its own form
// with its own Save, or read-only rows), the zones of the main column and the
// Activities feed with its Refresh. Cards are named by their heading, fields by their label.
// Consumers: features/entity-detail, conductors, machines, projects.
import { When, Then } from '../../bdd.fixtures';
import { expect } from '@playwright/test';
import type { Dialog, Page } from '@playwright/test';
import { activities, activityRows, activityTabRows, card, cardField, cardForm, cardRow, submitSaveForm, zone } from '../detail-cards';

/** Lets the server, not the browser, judge the card's input. */
async function skipBrowserValidation(page: Page, heading: string, label: string): Promise<void> {
  await cardForm(page, heading).evaluate((form: HTMLFormElement) => { form.noValidate = true; });
  await cardField(page, heading, label).evaluate((el) => el.removeAttribute('maxlength'));
}

When('I set {string} to {string} in the {string} card', async ({ page }, label: string, value: string, heading: string) => {
  await cardField(page, heading, label).fill(value);
});

When('I choose {string} for {string} in the {string} card', async ({ page }, values: string, label: string, heading: string) => {
  await cardField(page, heading, label).selectOption(values.split(', '));
});

When(
  'I set {string} to {string} in the {string} card past browser validation',
  async ({ page }, label: string, value: string, heading: string) => {
    await skipBrowserValidation(page, heading, label);
    await cardField(page, heading, label).fill(value);
  },
);

When('I save the {string} card', async ({ page }, heading: string) => {
  const form = cardForm(page, heading);
  await submitSaveForm(page, form, form.getByRole('button', { name: 'Save', exact: true }));
});

Then('the {string} card says {string}', async ({ page }, heading: string, text: string) => {
  await expect(card(page, heading)).toContainText(text, { timeout: 10000 });
});

Then('the {string} card field {string} holds {string}', async ({ page }, heading: string, label: string, value: string) => {
  await expect(cardField(page, heading, label)).toHaveValue(value);
});

Then('the {string} card offers {string} with Save', async ({ page }, heading: string, label: string) => {
  await expect(cardField(page, heading, label)).toBeEditable({ timeout: 10000 });
  await expect(cardForm(page, heading).getByRole('button', { name: 'Save', exact: true })).toBeVisible();
});

Then('the {string} card offers no Save and no inputs', async ({ page }, heading: string) => {
  await expect(card(page, heading)).toBeVisible({ timeout: 10000 });
  await expect(card(page, heading).locator('input:not([type="hidden"]), select, textarea')).toHaveCount(0);
  await expect(card(page, heading).getByRole('button', { name: 'Save', exact: true })).toHaveCount(0);
});

Then('the detail page has no {string} card', async ({ page }, heading: string) => {
  await expect(card(page, 'Identity')).toBeVisible({ timeout: 10000 });
  await expect(card(page, heading)).toHaveCount(0);
});

Then('the first card is {string}', async ({ page }, heading: string) => {
  await expect(page.locator('[data-canvas-region="inspector"] [data-zone-heading]').first()).toHaveText(heading, { timeout: 10000 });
});

Then('the {string} card shows {string} as {string}', async ({ page }, heading: string, label: string, value: string) => {
  const row = cardRow(page, heading, label);
  await expect(row).toHaveCount(1, { timeout: 10000 });
  await expect(row).toContainText(value);
  await expect(row.locator('input, select, textarea')).toHaveCount(0);
});

Then('the {string} card has no row {string}', async ({ page }, heading: string, label: string) => {
  await expect(card(page, heading)).toBeVisible({ timeout: 10000 });
  await expect(cardRow(page, heading, label)).toHaveCount(0);
});

/** Clicks a card's own Refresh and waits until its fresh form is swapped in. */
async function refreshCard(page: Page, heading: string): Promise<void> {
  const refreshed = page.waitForResponse((r) => r.request().method() === 'GET' && r.request().headers()['hx-request'] === 'true');
  await card(page, heading).getByRole('button', { name: 'Refresh', exact: true }).click();
  expect((await refreshed).status()).toBe(200);
  await expect(cardForm(page, heading)).toBeVisible();
}

When('I refresh the {string} card', async ({ page }, heading: string) => {
  const asked: string[] = [];
  const listener = async (dialog: Dialog): Promise<void> => {
    asked.push(dialog.message());
    await dialog.dismiss();
  };
  page.on('dialog', listener);
  try {
    await refreshCard(page, heading);
  }
  finally {
    page.off('dialog', listener);
  }
  expect(asked, 'A clean card refreshes without asking').toEqual([]);
});

When('I refresh the {string} card and keep my changes', async ({ page }, heading: string) => {
  const asked = new Promise<string>((resolve) => page.once('dialog', async (dialog) => {
    resolve(dialog.message());
    await dialog.dismiss();
  }));
  await card(page, heading).getByRole('button', { name: 'Refresh', exact: true }).click();
  expect(await asked).toContain('unsaved');
});

When('I refresh the {string} card and discard my changes', async ({ page }, heading: string) => {
  page.once('dialog', (dialog) => dialog.accept());
  await refreshCard(page, heading);
});

When('I refresh the Activities', async ({ page }) => {
  const zone = activities(page);
  const refreshed = page.waitForResponse((r) => r.request().method() === 'GET' && r.request().headers()['hx-request'] === 'true');
  await zone.getByRole('button', { name: 'Refresh', exact: true }).click();
  expect((await refreshed).status()).toBe(200);
});

// The time stands between the ticket and what happened to it.
Then('the Activities list {string} for {string}', async ({ page }, text: string, ticket: string) => {
  await expect(activityRows(page).filter({ hasText: ticket }).filter({ hasText: text })).toHaveCount(1, { timeout: 10000 });
});

Then('every activity starts with its ticket and names no System', async ({ page }) => {
  // Overview and tab alike: the main column holds no other event rows.
  const rows = await activityTabRows(page).all();
  expect(rows.length).toBeGreaterThan(0);
  for (const row of rows) {
    const ticket = await row.getByRole('link').first().innerText();
    expect(ticket).toMatch(/^[A-Z0-9]+-\d+$/);
    expect((await row.innerText()).trim().startsWith(ticket)).toBe(true);
    await expect(row).not.toContainText('System');
  }
});

When('I open the ticket of the first activity', async ({ page }) => {
  const link = activityTabRows(page).first().getByRole('link').first();
  const ticket = await link.innerText();
  await link.click();
  await expect(page).toHaveURL(new RegExp(`/ticket/${ticket}$`, 'i'));
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
});

Then('the Activities show {int} entries', async ({ page }, count: number) => {
  await expect(activityRows(page)).toHaveCount(count, { timeout: 10000 });
});

Then('the Activities tab lists {int} entries', async ({ page }, count: number) => {
  await expect(activityTabRows(page)).toHaveCount(count, { timeout: 10000 });
});

Then('the Activities do not list {string}', async ({ page }, text: string) => {
  await expect(activities(page)).toBeVisible();
  await expect(activityRows(page).filter({ hasText: text })).toHaveCount(0);
});

Then('the Activities say {string}', async ({ page }, text: string) => {
  await expect(activities(page)).toContainText(text, { timeout: 10000 });
  await expect(activityRows(page)).toHaveCount(0);
});

Then('the {string} card lets me select the link {string} for {string}', async ({ page }, heading: string, url: string, label: string) => {
  const link = cardRow(page, heading, label).getByRole('link', { name: url, exact: true });
  await expect(link).toBeVisible();
  await expect(link).toHaveAttribute('href', url);
  const before = page.url();
  const selected = await link.evaluate((element) => {
    const range = document.createRange(); range.selectNodeContents(element);
    const selection = window.getSelection(); selection?.removeAllRanges(); selection?.addRange(range);
    return selection?.toString();
  });
  expect(selected).toBe(url);
  expect(page.url()).toBe(before);
});

Then('the {string} zone comes before the {string} zone', async ({ page }, first: string, second: string) => {
  await expect(zone(page, first)).toBeVisible({ timeout: 10000 });
  const headings = (await page.locator('[data-canvas-region="main"] [data-zone-heading]').allInnerTexts()).map((text) => text.trim());
  expect(headings.indexOf(second), `No "${second}" zone among ${headings.join(", ")}`).toBeGreaterThan(-1);
  expect(headings.indexOf(first)).toBeLessThan(headings.indexOf(second));
});

Then('the {string} zone lists {int} rows', async ({ page }, heading: string, count: number) => {
  await expect(zone(page, heading).locator('[data-list-item]')).toHaveCount(count, { timeout: 10000 });
});

When('I follow {string} in the {string} zone', async ({ page }, link: string, heading: string) => {
  const target = zone(page, heading).getByRole('link', { name: link, exact: true });
  const path = new URL((await target.getAttribute('href')) ?? '', page.url()).pathname;
  await target.click();
  // The island swaps the page in place; wait for the address it lands on.
  await page.waitForURL((url) => url.pathname === path, { timeout: 10000 });
});

/** The name of the row the last `I open the first row` step opened. */
let openedRow: string | null = null;

When('I open the first row of the {string} zone', async ({ page }, heading: string) => {
  const link = zone(page, heading).locator('[data-list-item] [data-list-region="headline"] a').first();
  openedRow = (await link.innerText()).trim();
  await link.click();
});

Then('the page heading is the opened row\'s name', async ({ page }) => {
  expect(openedRow, 'No row was opened.').not.toBeNull();
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(openedRow!, { timeout: 20000 });
});
