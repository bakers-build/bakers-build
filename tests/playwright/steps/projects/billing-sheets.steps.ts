// Billing sheets of one disposable project: setup through the tools, the page
// actions through the browser. Feature: features/projects/billing-sheets.feature.
// Recorded hours and the project come from shared steps (week-sheet.steps.ts,
// billing-accounts.steps.ts); the day list, week grid and page text from shared ones too.
import { expect } from '@playwright/test';
import { Given, Then, When, test } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { openInDialog } from '../../support/dialog';
import { php } from '../../support/drush';
import { callTool } from '../../support/mcp';
import { pickOption } from '../../support/picker';
import { markDocument } from '../../support/shell';

const { After } = createBdd(test);
const PROJECT = 'Billing sheets world';
let sheetUuid = '';

function sheetState(): string {
  return php(
    'print (($s = current(\\Drupal::entityTypeManager()->getStorage("bb_track_billing_sheet")' +
      `->loadByProperties(["uuid" => "${sheetUuid}"]))) ? $s->get("state")->value . "|" . $s->get("external_reference")->value : "missing");`,
  );
}

Given('the lead drafts a billing sheet of project {string} for {string}', async ({ page }, project: string, day: string) => {
  expect(project).toBe(PROJECT);
  const account = php(
    '$p = current(\\Drupal::entityTypeManager()->getStorage("bb_project")->loadByProperties(["name" => "' + PROJECT + '"]));' +
      'print \\Drupal::service("bb_track.assignments")->defaultAccount((int) $p->id())->uuid();',
  );
  const result = await callTool(page.request, 'bakers_billing_sheet_create', { account, from: day, to: day });
  expect(result.isError, result.message).toBe(false);
  sheetUuid = (result.structuredContent?.sheet as { uuid: string }).uuid;
});

Given('the lead bills that sheet as {string}', async ({ page }, reference: string) => {
  const result = await callTool(page.request, 'bakers_billing_sheet_bill', { sheet: sheetUuid, external_reference: reference });
  expect(result.isError, result.message).toBe(false);
});

When('I open that billing sheet', async ({ page }) => {
  await page.goto(`/bakers/billing-sheets/${sheetUuid}`);
  await markDocument(page);
});

When('I open the billing sheet list', async ({ page }) => {
  await page.goto('/bakers/insights/billing-sheets');
});

When('I filter the billing sheets by the account of project {string}', async ({ page }, project: string) => {
  await pickOption(page, 'main', 'Account', project);
  await expect(page).toHaveURL(/filter%5Baccount%5D|filter\[account\]/);
});

When('I show the billing sheets in the state {string}', async ({ page }, state: string) => {
  await page.locator('[data-segmented-control][aria-label="State"]').getByRole('link', { name: state, exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`state=${state.toLowerCase()}`));
});

Then('the billing sheet list shows only that sheet', async ({ page }) => {
  await expect(page.locator('table tbody tr')).toHaveCount(1);
  await expect(page.locator(`table a[href$="/billing-sheets/${sheetUuid}"]`)).toBeVisible();
});

When('I open the Budgets tab', async ({ page }) => {
  await page.goto('/bakers/insights/budgets');
});

When('I create a sheet for {string} in the Budgets tab', async ({ page }, account: string) => {
  await page.goto('/bakers/insights/budgets');
  await openInDialog(page, page.getByRole('link', { name: `Create sheet for ${account}`, exact: true }));
  await page.locator('dialog[data-dialog][open]').getByRole('button', { name: 'Create sheet', exact: true }).click();
  await page.waitForURL(/\/billing-sheets\/[0-9a-f-]{36}$/);
});

Then('the billing account {string} offers no sheet', async ({ page }, account: string) => {
  await expect(page.getByRole('rowheader').filter({ hasText: account })).toBeVisible();
  await expect(page.getByRole('link', { name: `Create sheet for ${account}`, exact: true })).toHaveCount(0);
});

async function confirmAction(page: import('@playwright/test').Page, action: string, reference?: string) {
  await openInDialog(page, page.getByRole('link', { name: action, exact: true }));
  const dialog = page.locator('dialog[data-dialog][open]');
  if (reference !== undefined) {
    await dialog.getByLabel('External reference').fill(reference);
  }
  await dialog.getByRole('button', { name: action, exact: true }).click();
}

When('I press {string} on the billing sheet and confirm with the reference {string}', async ({ page }, action: string, reference: string) => {
  await confirmAction(page, action, reference);
});

When('I press {string} on the billing sheet and confirm', async ({ page }, action: string) => {
  await confirmAction(page, action);
});

Then('the billing sheet is billed with the reference {string}', async ({}, reference: string) => {
  expect(sheetState()).toBe(`billed|${reference}`);
});

Then('the billing sheet is voided', async () => {
  expect(sheetState().split('|')[0]).toBe('voided');
});

Then('the billing sheet page shows the reference {string}', async ({ page }, reference: string) => {
  await page.reload();
  await expect(page.getByText(reference).first()).toBeVisible();
});

Then('the billing sheet page shows the state {string}', async ({ page }, state: string) => {
  await page.reload();
  await expect(page.locator('[data-component-id="bb_theme:badge"]').getByText(state, { exact: true }).first()).toBeVisible();
});

Then('the billing report/sheet row {string} reads {string} under {string}', async ({ page }, row: string, value: string, column: string) => {
  const table = page.getByRole('table');
  const headers = (await table.getByRole('columnheader').allInnerTexts()).map((h) => h.trim());
  const index = headers.indexOf(column);
  expect(index, `No column "${column}" in ${headers.join(', ')}`).toBeGreaterThan(-1);
  const cells = table.getByRole('row').filter({ hasText: row }).last().locator('th, td');
  await expect(cells.nth(index)).toContainText(value);
});

Then('the billing sheet page offers no {string} action', async ({ page }, action: string) => {
  await expect(page.getByRole('link', { name: action, exact: true })).toHaveCount(0);
});

Then('the worklogs of project {string} are open again', async ({}, project: string) => {
  expect(project).toBe(PROJECT);
  const open = php(
    '$p = current(\\Drupal::entityTypeManager()->getStorage("bb_project")->loadByProperties(["name" => "' + PROJECT + '"]));' +
      '$s = \\Drupal::entityTypeManager()->getStorage("bb_track_worklog");' +
      'print count($s->loadByProperties(["project_id" => $p->id(), "voided" => 0])) . "|" .' +
      ' count(array_filter($s->loadByProperties(["project_id" => $p->id(), "voided" => 0]), fn($w) => $w->get("billing_sheet_id")->isEmpty()));',
  );
  expect(open).toBe('2|2');
});

Then('opening the billing sheet list answers with status {int}', async ({ page }, status: number) => {
  const response = await page.goto('/bakers/insights/billing-sheets');
  expect(response?.status()).toBe(status);
});

// Sheets are retained (never deletable): void what is left, then drop the hours.
After({ tags: '@feature:billing-sheets' }, async () => {
  php(
    '$etm = \\Drupal::entityTypeManager();' +
      '$p = current($etm->getStorage("bb_project")->loadByProperties(["name" => "' + PROJECT + '"]));' +
      'if (!$p) { print "none"; return; }' +
      '$w = $etm->getStorage("bb_track_worklog");' +
      '$sheets = $etm->getStorage("bb_track_billing_sheet");' +
      'foreach ($w->loadByProperties(["project_id" => $p->id()]) as $e) {' +
      ' if (!$e->get("billing_sheet_id")->isEmpty()) { $s = $e->get("billing_sheet_id")->entity;' +
      '  if ($s && $s->get("state")->value !== "voided") { \\Drupal::service("bb_track.billing_sheets")->void($s); } } }' +
      '$w->delete($w->loadByProperties(["project_id" => $p->id()])); print "ok";',
  );
});
