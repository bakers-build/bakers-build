// The project's Billing tab and the page each row opens: the Add account
// dialog, Edit, Make default and Archive.
// Project/tab navigation and the absent-tab assertion come from shell.steps.ts,
// project-overview.steps.ts and group-detail.steps.ts; this file adds only the
// fixture project, the face's rows and actions and the route's status.
import { Given, When, Then } from '../../bdd.fixtures';
import { expect, type Locator, type Page } from '@playwright/test';
import { php, phpUnderLock } from '../../support/drush';
import { safe } from '../../support/listing';
import { openInDialog } from '../../support/dialog';
import { CONTENT_ISLAND, PAGE_HEADER_ISLAND, markDocument } from '../../support/shell';

const routeStatus = new WeakMap<object, { status: number; location: string; body?: string }>();

function projectAccountRoute(name: string): string {
  const url = php(
    '$p = current(\\Drupal::entityTypeManager()->getStorage("bb_project")' +
      `->loadByProperties(["name" => "${safe(name)}"]));` +
      'print $p ? \\Drupal::service("url_generator")->generateFromRoute("bb_track.account", ["bb_project" => $p->uuid(), "bb_workspace" => "bakers"]) : "";',
  );
  if (!url) {
    throw new Error(`No bb_project named "${name}" exists.`);
  }
  return url;
}

/**
 * Recreates a project in the same group, teams and owner as a seeded one, so
 * the seeded editors edit it and every run starts from its automatic default.
 * Saved through entity storage, not as an import, so the default is created.
 */
async function projectLike(name: string, model: string, fresh: boolean): Promise<void> {
  const created = await phpUnderLock(
    [
      '$storage = \\Drupal::entityTypeManager()->getStorage("bb_project");',
      `$old = $storage->loadByProperties(["name" => "${safe(name)}"]);`,
      fresh ? '' : 'if ($old) { print current($old)->id(); return; }',
      // Its tickets go first: the recreated project reuses the key, so a
      // ticket left behind would share the new tickets' identifiers.
      '$tickets = \\Drupal::entityTypeManager()->getStorage("bb_ticket");',
      'foreach ($old as $o) { $tickets->delete($tickets->loadByProperties(["project_id" => $o->id()])); }',
      // Its billing accounts stay behind: they are archive-only by design.
      '$storage->delete($old);',
      `$model = current($storage->loadByProperties(["name" => "${safe(model)}"]));`,
      'if ($model) {',
      `$p = $storage->create(["name" => "${safe(name)}", "group_id" => $model->get("group_id")->getValue(),`,
      '"teams" => $model->get("teams")->getValue(), "owner_user_id" => $model->get("owner_user_id")->getValue()]);',
      '$p->save(); print $p->id(); }',
    ].join(' '),
  );
  expect(created, `The project "${name}" could not be created like "${model}"`).toMatch(/^\d+$/);
}

Given('a fresh project {string} set up like {string}', async ({}, name: string, model: string) => {
  await projectLike(name, model, true);
});

// For a project whose billing sheets keep it: sheets are never deleted.
Given('a project {string} set up like {string}', async ({}, name: string, model: string) => {
  await projectLike(name, model, false);
});

Then(
  'the project {string} has exactly one active default billing account with external ID {string}',
  async ({}, name: string, externalId: string) => {
    const ids = php(
      [
        '$etm = \\Drupal::entityTypeManager();',
        `$p = current($etm->getStorage("bb_project")->loadByProperties(["name" => "${safe(name)}"]));`,
        '$ids = $p ? $etm->getStorage("bb_track_account")->getQuery()->accessCheck(FALSE)',
        '->condition("project_id", $p->id())->condition("is_default", 1)->condition("active", 1)->execute() : [];',
        'print implode(",", array_map(fn ($a) => $a->get("external_id")->value,',
        '$etm->getStorage("bb_track_account")->loadMultiple($ids)));',
      ].join(' '),
    );
    expect(ids).toBe(externalId);
  },
);

When('I visit the billing route for the project {string}', async ({ page }, name: string) => {
  await page.goto(projectAccountRoute(name));
  await markDocument(page);
});

When('I request the billing route for the project {string}', async ({ page }, name: string) => {
  const response = await page.request.get(projectAccountRoute(name), { maxRedirects: 0 });
  routeStatus.set(page, {
    status: response.status(),
    location: response.headers().location ?? '',
    body: await response.text(),
  });
});

Then('the billing route answers {int}', async ({ page }, status: number) => {
  expect(routeStatus.get(page)?.status).toBe(status);
});

Then('the billing route redirects to sign-in', async ({ page }) => {
  const answer = routeStatus.get(page);
  expect(answer?.status).toBe(302);
  expect(answer?.location).toContain('/user/login');
});

Then('the tab {string} is offered', async ({ page }, tab: string) => {
  await expect(page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: tab, exact: true })).toBeVisible();
});

/** The table row of one active account; archived ones live in the collapsible. */
function accountRow(page: Page, name: string): Locator {
  return page
    .locator(CONTENT_ISLAND)
    .getByRole('row')
    .filter({ has: page.getByRole('link', { name, exact: true }) });
}

Then('the billing account {string} is listed as the default', async ({ page }, name: string) => {
  await expect(accountRow(page, name)).toContainText('Default');
});

Then('the billing account {string} is listed without the default mark', async ({ page }, name: string) => {
  await expect(accountRow(page, name)).toBeVisible();
  await expect(accountRow(page, name)).not.toContainText('Default');
});

Then('the row of the billing account {string} shows {string}', async ({ page }, name: string, value: string) => {
  await expect(accountRow(page, name)).toContainText(value);
});

// The mouse on another cell, not on the name: the row's one link covers it, so
// a locator click on the cell would wait for the link to go away.
When('I click the row of the billing account {string}', async ({ page }, name: string) => {
  const cell = accountRow(page, name).getByRole('cell').nth(1);
  await cell.scrollIntoViewIfNeeded();
  const box = await cell.boundingBox();
  expect(box).not.toBeNull();
  await page.mouse.click(box!.x + box!.width / 2, box!.y + box!.height / 2);
  await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible();
});

When('I open the billing account {string} with the keyboard', async ({ page }, name: string) => {
  await accountRow(page, name).getByRole('link').press('Enter');
  await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible();
});

const ACTIONS = ['Make default', 'Archive', 'Edit'];

Then('the billing account page offers the actions {string}', async ({ page }, list: string) => {
  const offered = labels(list);
  const header = page.locator(PAGE_HEADER_ISLAND);
  for (const name of ACTIONS) {
    await expect(header.getByRole(name === 'Edit' ? 'link' : 'button', { name, exact: true })).toHaveCount(offered.includes(name) ? 1 : 0);
  }
});

When('I create the billing account {string} in the dialog', async ({ page }, name: string) => {
  // The page header's action, top right.
  await openInDialog(page, page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Add account', exact: true }));
  const dialog = page.locator('dialog[open]');
  await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill(name);
  await page.getByRole('button', { name: 'Create billing account', exact: true }).click();
  await expect(page.getByText('Billing account created.')).toBeVisible();
  await markDocument(page);
});

When('I create the billing account {string} with external ID {string} in the dialog', async ({ page }, name: string, externalId: string) => {
  await openInDialog(page, page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Add account', exact: true }));
  const dialog = page.locator('dialog[open]');
  await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill(name);
  await dialog.getByRole('textbox', { name: 'External ID', exact: true }).fill(externalId);
  await page.getByRole('button', { name: 'Create billing account', exact: true }).click();
  await expect(page.getByText('Billing account created.')).toBeVisible();
  await markDocument(page);
});

const DIALOG = 'dialog[open]';

/** A comma-separated step parameter as a list of labels. */
function labels(list: string): string[] {
  return list.split(',').map((label) => label.trim()).filter(Boolean);
}

When('I open the new billing account dialog', async ({ page }) => {
  await openInDialog(page, page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Add account', exact: true }));
  await expect(page.locator(DIALOG)).toBeVisible();
});

When('I open the edit dialog on the billing account page', async ({ page }) => {
  await openInDialog(page, page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Edit', exact: true }));
  await expect(page.locator(DIALOG)).toBeVisible();
});

Then(
  'the billing account dialog offers the types {string} with {string} chosen',
  async ({ page }, types: string, chosen: string) => {
    const group = page.locator(DIALOG).getByRole('group', { name: 'Type', exact: true });
    await expect(group.getByRole('radio')).toHaveCount(labels(types).length);
    for (const type of labels(types)) {
      await expect(group.getByRole('radio', { name: type, exact: true })).toBeChecked({ checked: type === chosen });
    }
  },
);

// Type and budget refresh the dialog's term fields; wait until htmx settled.
When('I pick {string} as {string} in the billing account dialog', async ({ page }, option: string, field: string) => {
  const refreshed = page.waitForResponse((response) => response.request().method() === 'POST');
  await page.locator(DIALOG).getByRole('group', { name: field, exact: true }).getByText(option, { exact: true }).click();
  await refreshed;
  await settled(page);
});

async function settled(page: Page): Promise<void> {
  await expect(page.locator(`${DIALOG} .htmx-request, ${DIALOG} .htmx-settling`)).toHaveCount(0);
}

/** The form: the dialog, or the page without JavaScript. */
function accountForm(page: Page): Locator {
  return page.locator('form').filter({ has: page.getByRole('group', { name: 'Type', exact: true }) });
}

/** One milestone row, counted from 1 as its label does. */
function milestoneRow(page: Page, number: number): Locator {
  return accountForm(page).getByRole('group', { name: `Milestone ${number}`, exact: true });
}

Then('the billing account dialog explains {string}', async ({ page }, sentence: string) => {
  await expect(accountForm(page)).toContainText(sentence);
});

Then('{string} is chosen as {string} in the billing account dialog', async ({ page }, option: string, field: string) => {
  await expect(accountForm(page).getByRole('group', { name: field, exact: true }).getByRole('radio', { name: option, exact: true })).toBeChecked();
});

Then('the billing account field {string} has the value {string}', async ({ page }, field: string, value: string) => {
  await expect(accountForm(page).getByLabel(field, { exact: true })).toHaveValue(value);
});

When(
  'I add the milestone {string} with the fee {string} and the date {string}',
  async ({ page }, name: string, fee: string, date: string) => {
    const rows = accountForm(page).getByRole('group', { name: /^Milestone \d+$/ });
    const number = (await rows.count()) + 1;
    await accountForm(page).getByRole('button', { name: 'Add milestone', exact: true }).click();
    const row = milestoneRow(page, number);
    // The new row takes the focus.
    await expect(row.getByLabel('Milestone', { exact: true })).toBeFocused();
    await row.getByLabel('Milestone', { exact: true }).fill(name);
    await row.getByLabel('Planned', { exact: true }).fill(date);
    await row.getByLabel('Fee in €', { exact: true }).fill(fee);
    await row.getByLabel('Fee in €', { exact: true }).blur();
  },
);

When('I set the fee of milestone {int} to {string}', async ({ page }, number: number, fee: string) => {
  const field = milestoneRow(page, number).getByLabel('Fee in €', { exact: true });
  await field.fill(fee);
  await field.blur();
});

When('I remove the milestone {string}', async ({ page }, name: string) => {
  await accountForm(page).getByRole('button', { name: `Remove milestone ${name}`, exact: true }).click();
});

Then('the milestones add up to {string}', async ({ page }, summary: string) => {
  await expect(accountForm(page).locator('[data-form-rows-summary]')).toHaveText(summary);
});

Then('milestone {int} is {string} with the fee {string}', async ({ page }, number: number, name: string, fee: string) => {
  const row = milestoneRow(page, number);
  await expect(row.getByLabel('Milestone', { exact: true })).toHaveValue(name);
  await expect(row.getByLabel('Fee in €', { exact: true })).toHaveValue(fee);
});

Then('milestone {int} says {string}', async ({ page }, number: number, message: string) => {
  await expect(milestoneRow(page, number)).toContainText(message);
});

Then('the focus is on the name of milestone {int}', async ({ page }, number: number) => {
  await expect(milestoneRow(page, number).getByLabel('Milestone', { exact: true })).toBeFocused();
});

// Releasing has its own scenarios; here it is the state the dialog opens in.
Given('the single fee of the billing account {string} is released', async ({}, name: string) => {
  const released = await phpUnderLock(
    [
      `$found = \\Drupal::entityTypeManager()->getStorage("bb_track_account")->loadByProperties(["name" => "${safe(name)}", "active" => 1]);`,
      '$a = end($found);',
      '\\Drupal::service("account_switcher")->switchTo(\\Drupal\\user\\Entity\\User::load(1));',
      '\\Drupal::service("bb_track.account_fees")->release($a, "single"); print "released";',
    ].join(' '),
  );
  expect(released).toBe('released');
});

Then('the billing account field {string} is locked because the fee is released', async ({ page }, field: string) => {
  const control = accountForm(page).getByLabel(field, { exact: true });
  await expect(control).toBeDisabled();
  await expect(control).toHaveAccessibleDescription(/released/);
});

When('I choose {string} as {string} on the billing account page', async ({ page }, option: string, field: string) => {
  await accountForm(page).getByRole('group', { name: field, exact: true }).getByText(option, { exact: true }).click();
});

When('I press {string} on the billing account page', async ({ page }, button: string) => {
  await accountForm(page).getByRole('button', { name: button, exact: true }).click();
});

When('I open the edit page on the billing account page', async ({ page }) => {
  await page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Edit', exact: true }).click();
  await expect(accountForm(page)).toBeVisible();
});

Then('the billing account page says {string}', async ({ page }, message: string) => {
  await expect(page.getByText(message)).toBeVisible();
  await markDocument(page);
});

Then('the billing account dialog shows the fields {string}', async ({ page }, fields: string) => {
  for (const field of labels(fields)) {
    await expect(page.locator(DIALOG).getByLabel(field, { exact: true })).toBeVisible();
  }
});

Then('the billing account dialog does not show the fields {string}', async ({ page }, fields: string) => {
  for (const field of labels(fields)) {
    await expect(page.locator(DIALOG).getByLabel(field, { exact: true })).toHaveCount(0);
  }
});

When('I fill the billing account field {string} with {string}', async ({ page }, field: string, value: string) => {
  await accountForm(page).getByLabel(field, { exact: true }).fill(value);
});

When('I submit the billing account dialog', async ({ page }) => {
  await page.locator(DIALOG).getByRole('button', { name: /^(Create billing account|Save changes)$/ }).click();
});

// A required field the browser refuses to submit, or a server error on it.
Then('the billing account dialog marks the field {string} as invalid', async ({ page }, field: string) => {
  const input = page.locator(DIALOG).getByLabel(field, { exact: true });
  await expect.poll(() => input.evaluate((el) => el.matches(':invalid') || el.getAttribute('aria-invalid') === 'true')).toBe(true);
  await expect(page.locator(DIALOG)).toBeVisible();
});

Then('the billing account dialog closes with {string}', async ({ page }, message: string) => {
  await expect(page.getByText(message)).toBeVisible();
  await expect(page.locator(DIALOG)).toHaveCount(0);
  await markDocument(page);
});

Then('the billing account field {string} is empty', async ({ page }, field: string) => {
  await expect(page.locator(DIALOG).getByLabel(field, { exact: true })).toHaveValue('');
});

When('I create the billing account {string} on its own page', async ({ page }, name: string) => {
  // The page header's action, top right.
  await page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Add account', exact: true }).click();
  await page.getByRole('textbox', { name: 'Name', exact: true }).fill(name);
  await page.getByRole('button', { name: 'Create billing account', exact: true }).click();
  await expect(page.getByText('Billing account created.')).toBeVisible();
  await markDocument(page);
});

When('I make the billing account the default on its page', async ({ page }) => {
  await page.locator(PAGE_HEADER_ISLAND).getByRole('button', { name: 'Make default', exact: true }).click();
});

When('I archive the billing account on its page', async ({ page }) => {
  await page.locator(PAGE_HEADER_ISLAND).getByRole('button', { name: 'Archive', exact: true }).click();
});

Then('the archived billing account {string} is still listed', async ({ page }, name: string) => {
  const archived = page.locator(CONTENT_ISLAND).locator('details, [data-collapsible]').filter({ hasText: 'Archived accounts' });
  await expect(archived).toContainText(name);
  await expect(archived.locator('a')).toHaveText([name]);
});

// "Backend: 900, Go-live: 100": milestones of the project with their fees.
Given(
  'the project {string} has the account {string} with the milestone fees {string}',
  async ({}, project: string, account: string, list: string) => {
    const fees = labels(list).map((entry) => entry.split(':').map((part) => part.trim()));
    const created = await phpUnderLock(
      [
        '$etm = \\Drupal::entityTypeManager();',
        '$lead = current($etm->getStorage("user")->loadByProperties(["name" => "north-lead"]));',
        '\\Drupal::service("account_switcher")->switchTo($lead);',
        `$p = current($etm->getStorage("bb_project")->loadByProperties(["name" => "${safe(project)}"]));`,
        `$a = \\Drupal::service("bb_track.assignments")->saveAccount((int) $p->id(), ["name" => "${safe(account)}"]);`,
        '$list = [];',
        ...fees.map(
          ([name, fee]) =>
            `$m = $etm->getStorage("bb_milestone")->create(["name" => "${safe(name)}", "project_id" => $p->id()]); $m->save();` +
            `$list[] = ["milestone" => $m, "fee" => "${safe(fee)}"];`,
        ),
        '\\Drupal::service("bb_track.account_fees")->saveFees($a, ["billing_type" => "fixed_fee", "fee_kind" => "milestones"], $list);',
        'print $a->id();',
      ].join(' '),
    );
    expect(created).toMatch(/^\d+$/);
  },
);

/** The page of the newest account of this name; a rerun leaves older ones. */
function accountPageRoute(name: string): string {
  return php(
    [
      '$s = \\Drupal::entityTypeManager()->getStorage("bb_track_account");',
      `$a = $s->load(max($s->getQuery()->accessCheck(FALSE)->condition("name", "${safe(name)}")->execute()));`,
      'print \\Drupal::service("url_generator")->generateFromRoute("bb_track.account_page", ["bb_workspace" => "bakers",',
      '"bb_project" => $a->get("project_id")->entity->uuid(), "bb_track_account" => $a->id()]);',
    ].join(' '),
  );
}

When('I visit the page of the billing account {string}', async ({ page }, name: string) => {
  await page.goto(accountPageRoute(name));
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();
});

When('I request the page of the billing account {string}', async ({ page }, name: string) => {
  const response = await page.request.get(accountPageRoute(name), { maxRedirects: 0 });
  routeStatus.set(page, { status: response.status(), location: '', body: await response.text() });
});

Then('the answer shows no price', async ({ page }) => {
  const body = routeStatus.get(page)?.body;
  expect(body).toBeTruthy();
  expect(body).not.toMatch(/€\s?\d/);
});

Then('the billing account page shows the key figure {string} with {string}', async ({ page }, label: string, value: string) => {
  await expect(page.locator(CONTENT_ISLAND).getByRole('group', { name: `${value} ${label}`, exact: true })).toBeVisible();
});

Then('the billing account page shows the property {string} with {string}', async ({ page }, label: string, value: string) => {
  const row = page.locator(CONTENT_ISLAND).getByRole('listitem').filter({ has: page.getByText(label, { exact: true }) });
  await expect(row).toContainText(value);
  await expect(row.locator('script, b, i, strong, em')).toHaveCount(0);
});

When('I edit the billing account on its page to external ID {string}', async ({ page }, externalId: string) => {
  const address = page.url();
  await openInDialog(page, page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Edit', exact: true }));
  const dialog = page.locator(DIALOG);
  await dialog.getByRole('textbox', { name: 'External ID', exact: true }).fill(externalId);
  await dialog.getByRole('button', { name: 'Save changes', exact: true }).click();
  await expect(page.getByText('Billing account saved.')).toBeVisible();
  await expect(page).toHaveURL(address);
});

When('I release the fee {string} on the billing account page', async ({ page }, fee: string) => {
  await page.locator(CONTENT_ISLAND).getByRole('button', { name: `Release ${fee}`, exact: true }).click();
});

Then('the fee {string} offers no release', async ({ page }, fee: string) => {
  const row = page.locator(CONTENT_ISLAND).getByRole('row').filter({ has: page.getByRole('rowheader', { name: fee, exact: true }) });
  await expect(row).toContainText('Released');
  await expect(row.getByRole('button')).toHaveCount(0);
});
