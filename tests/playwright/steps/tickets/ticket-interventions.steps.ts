// The ticket page as an intervention surface: AI agents drive the workflow,
// a person cancels the ticket or one run, and Settings hold the exceptions.
// Every scenario creates its own disposable ticket through drush, so no seeded
// fixture is changed and the suite stays re-runnable.
import { Given, When, Then } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { expect, type Locator, type Page } from '@playwright/test';
import { test } from '../../bdd.fixtures';
import { markDocument } from '../../support/shell';
import {
  createDisposableTicket,
  deleteDisposableTicket,
  lastLine,
  subject,
} from '../../support/disposable-ticket';

const { After } = createBdd(test);

After({ tags: '@feature:ticket-interventions or @feature:run-canonical' }, async ({ page }) => {
  deleteDisposableTicket(page);
});

Given('a disposable {string} ticket in state {string}', async ({ page }, workflow: string, state: string) => {
  createDisposableTicket(page, workflow, state, null);
});

Given('a disposable {string} ticket in state {string} with a running run', async ({ page }, workflow: string, state: string) => {
  createDisposableTicket(page, workflow, state, { state: 'running' });
});

Given('a disposable {string} ticket in state {string} whose last {int} runs failed with {string}', async ({ page }, workflow: string, state: string, count: number, reason: string) => {
  createDisposableTicket(page, workflow, state, { state: 'failed', count, reason });
});

// Three failed runs in a row trip the failed-run circuit breaker.
Given('a disposable {string} ticket in state {string} parked after repeated failed runs', async ({ page }, workflow: string, state: string) => {
  createDisposableTicket(page, workflow, state, { state: 'failed', count: 3, reason: 'ddev start failed' });
});

When('I visit the disposable ticket', async ({ page }) => {
  await page.goto(subject(page).url);
  await markDocument(page);
});

/** Every link or menu item with this name, whether its menu is open or not. */
export function offers(page: Page, name: string) {
  // A closed menu hides its items, so they are found by their text.
  return page.getByRole('link', { name, exact: true })
    .or(page.locator('[data-action-menu] [role="menuitem"]').filter({ hasText: new RegExp(`^\\s*${name}\\s*$`) }));
}

/**
 * An action the page offers: a link, or an item of an action menu in the page
 * header or a row. The menu that holds the item is opened first.
 */
async function offered(page: Page, name: string) {
  const action = offers(page, name).first();
  await expect(action).toBeAttached();
  const menu = action.locator('xpath=ancestor::details[@data-action-menu]');
  if (await menu.count() > 0 && !(await menu.evaluate((el) => (el as HTMLDetailsElement).open))) {
    await menu.locator('summary').click();
  }
  return action;
}

When('I open {string}', async ({ page }, name: string) => {
  await (await offered(page, name)).click();
});

/** The Runs trail on the ticket page. */
function runsTrail(page: Page) {
  return page.getByRole('list', { name: 'Newest runs' });
}

/** The disposable run's trail step, found by its canonical link, which every reader gets. */
function disposableRunStep(page: Page) {
  const { runId } = subject(page);
  return runsTrail(page).getByRole('listitem').filter({ has: page.locator(`[href$="/run/${runId}"]`) });
}

Then('the disposable run\'s step in the Runs trail is {string}', async ({ page }, state: string) => {
  await expect(disposableRunStep(page).getByRole('link')).toHaveText(new RegExp(`· ${state}$`));
});

Then('the disposable run\'s step does not offer {string}', async ({ page }, name: string) => {
  const step = disposableRunStep(page);
  await expect(step).toBeVisible();
  await expect(step.getByRole('link', { name, exact: true })).toHaveCount(0);
});

When('the ticket\'s conductor claims the disposable ticket on its next check', async ({ page }) => {
  const { ticket } = subject(page);
  // What the conductor's poll does: claim the ticket it is assigned.
  expect(lastLine(
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${ticket}"); print \\Drupal::service("bb_core.run_claim")->claim($t, $t->getConductor())->getRunState();`,
  )).toBe('claimed');
});

Then('the newest run in the Runs trail is {string}', async ({ page }, state: string) => {
  // The trail runs oldest to newest.
  await expect(runsTrail(page).getByRole('listitem').last().getByRole('link')).toHaveText(new RegExp(`· ${state}$`));
});

Then('the dialog names the disposable run and that the conductor may start another run', async ({ page }) => {
  const { runId } = subject(page);
  const dialog = page.locator('#bakers-overlay dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText(`Run #${runId} stops.`);
  await expect(dialog).toContainText('the runner may start another run');
});

Then('the dialog\'s first choice is {string}', async ({ page }, name: string) => {
  // The choices, after the dialog's own Close button.
  const controls = page.locator('#bakers-overlay dialog').locator('a[href], button:not([disabled]):not([data-dialog-close]), input[type="submit"]');
  await expect(controls.first()).toHaveAccessibleName(name);
});

Then('a dialog asks {string}', async ({ page }, question: string) => {
  const dialog = page.locator('#bakers-overlay dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog).toContainText(question);
});

When('I choose {string} in the dialog', async ({ page }, name: string) => {
  const dialog = page.locator('#bakers-overlay dialog');
  const control = dialog.getByRole('button', { name, exact: true }).or(dialog.getByRole('link', { name, exact: true }));
  await control.first().click();
  await expect(dialog).toBeHidden();
});

When('I close the dialog with its close button', async ({ page }) => {
  const dialog = page.locator('#bakers-overlay > dialog');
  await dialog.getByRole('button', { name: 'Close dialog', exact: true }).click();
  await expect(dialog).toBeHidden();
});

When('I press Escape in the dialog', async ({ page }) => {
  const dialog = page.locator('#bakers-overlay dialog');
  await expect(dialog).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
});

Then('the confirmation is a page of its own', async ({ page }) => {
  await expect(page).toHaveURL(/\/action\?/);
  await expect(page.locator('#bakers-overlay dialog')).toHaveCount(0);
  await expect(page.getByRole('button', { name: /^(Cancel ticket|Freeze ticket|Unfreeze ticket)$/ })).toBeVisible();
});

When('I choose {string} on the page', async ({ page }, name: string) => {
  await page.getByRole('button', { name, exact: true }).click();
  await expect(page).not.toHaveURL(/\/action\?/);
});

Then('the disposable ticket is in state {string}', async ({ page }, state: string) => {
  const { ticket } = subject(page);
  await expect.poll(() => lastLine(
    `print current(\\Drupal::entityTypeManager()->getStorage("bb_ticket")->loadByProperties(["uuid" => "${ticket}"]))->getState()->getId();`,
  )).toBe(state);
});

Then('the disposable run is {string}', async ({ page }, state: string) => {
  const { run } = subject(page);
  expect(run, 'the scenario created a run').toBeDefined();
  await expect.poll(() => lastLine(
    `print current(\\Drupal::entityTypeManager()->getStorage("bb_run")->loadByProperties(["uuid" => "${run}"]))->getRunState();`,
  )).toBe(state);
});

Then('the page says {string}', async ({ page }, text: string) => {
  await expect(page.locator('body')).toContainText(text);
});

Then('the ticket page offers no workflow step', async ({ page }) => {
  await expect(page.locator('[name^="bb_transition_"]')).toHaveCount(0);
  for (const name of ['Qualify', 'Start work', 'Redo plan', 'Request review', 'Done', 'Requalify']) {
    await expect(page.getByRole('button', { name, exact: true })).toHaveCount(0);
  }
  await expect(await offered(page, 'Freeze ticket')).toBeVisible();
  await expect(await offered(page, 'Cancel ticket')).toBeVisible();
});

Then('the ticket page offers {string}', async ({ page }, name: string) => {
  await expect(await offered(page, name)).toBeVisible();
});

Then('the ticket page does not offer {string}', async ({ page }, name: string) => {
  // Offered links are asserted visible first, so absence here is not a slow render.
  await expect(page.locator('[data-canvas-region="inspector"]')).toContainText('Assignee');
  await expect(offers(page, name)).toHaveCount(0);
});

Then('the page header names the stall {string}', async ({ page }, reason: string) => {
  await expect(page.locator('[data-page-header]')).toContainText(reason);
});

Then('the {string} stall in the page header names when it ends', async ({ page }, reason: string) => {
  const badge = page.locator('[data-page-header] [data-badge]').filter({ has: page.locator('[data-badge-label]', { hasText: reason }) }).first();
  await expect(badge.locator('time[datetime]')).toHaveCount(1);
});

Then('the Properties block offers no picker', async ({ page }) => {
  const inspector = page.locator('[data-canvas-region="inspector"]');
  await expect(inspector).toContainText('Assignee');
  await expect(inspector.locator('[data-option-picker-name]')).toHaveCount(0);
});

Then('the ticket page offers no intervention', async ({ page }) => {
  for (const name of ['Freeze ticket', 'Unfreeze ticket', 'Cancel ticket', 'Cancel run', 'Retry', 'Re-dispatch', 'Edit']) {
    await expect(offers(page, name)).toHaveCount(0);
  }
});

/** The ticket's text fields are there, and no other ticket field. */
async function offersOnlyTextFields(scope: Locator) {
  for (const name of ['title[0][value]', 'description[0][value]', 'env_vars[0][value]']) {
    await expect(scope.locator(`[name="${name}"]`)).toBeVisible();
  }
  // Prefixes: a field's inputs are named `field[0][...]` or `field[]`.
  for (const name of ['identifier', 'priority', 'parent_id', 'blocked_by', 'origin', 'labels', 'state']) {
    await expect(scope.locator(`[name="${name}"], [name^="${name}["]`)).toHaveCount(0);
  }
  await expect(scope.locator('[name^="bb_transition_"]')).toHaveCount(0);
}

Then('the dialog offers only title, description and env vars', async ({ page }) => {
  const dialog = page.locator('#bakers-overlay dialog');
  await expect(dialog).toBeVisible();
  await offersOnlyTextFields(dialog);
});

Then('the ticket headline ends with {string}', async ({ page }, title: string) => {
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(new RegExp(`${title}$`));
});

/** The in-place editor's fields: title, description, acceptance criteria; no env vars. */
Then('the main column offers only title, description and acceptance criteria', async ({ page }) => {
  const main = page.locator('[data-canvas-region="main"]');
  for (const name of ['title[0][value]', 'description[0][value]', 'acceptance']) {
    await expect(main.locator(`[name="${name}"]`)).toBeVisible();
  }
  await expect(page.locator('[name="env_vars[0][value]"]')).toHaveCount(0);
});

Then('no dialog is open', async ({ page }) => {
  await expect(page.locator('#bakers-overlay dialog[open]')).toHaveCount(0);
});

When('I save the in-place editor', async ({ page }) => {
  await page.getByRole('button', { name: 'Save changes', exact: true }).click();
});

Then('the in-place editor renders inside the app shell', async ({ page }) => {
  await expect(page).toHaveURL(/\/edit\/inline$/);
  await expect(page.locator('[data-sidebar]')).toBeVisible();
});

Then('the in-place editor of the disposable ticket answers {int} to a read and to a save', async ({ page }, status: number) => {
  const url = page.url().replace(/[?#].*$/, '') + '/edit/inline';
  expect((await page.request.get(url)).status()).toBe(status);
  expect((await page.request.post(url, { form: { 'title[0][value]': 'Forged', op: 'Save changes' } })).status()).toBe(status);
});
