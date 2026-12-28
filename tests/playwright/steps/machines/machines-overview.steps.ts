// Machine listing in the user-area rail.
import { When, Then, test } from '../../bdd.fixtures';
import { createBdd, type DataTable } from 'playwright-bdd';
import { randomUUID } from 'node:crypto';
const { After } = createBdd(test);
import { expect } from '@playwright/test';
import type { Locator, Page } from '@playwright/test';
import { cardRow, zone } from '../../support/detail-cards';
import { php } from '../../support/drush';
import { SEARCH_TOOLBAR, safe } from '../../support/listing';
import { CONTENT_ISLAND, markDocument } from '../../support/shell';

const USER_LIST_FORM = '#views-exposed-form-machines-user-list';

function uidOf(name: string): string {
  const uid = php(
    'print (($u = current(\\Drupal::entityTypeManager()->getStorage("user")' +
      `->loadByProperties(["name" => "${safe(name)}"]))) ? $u->id() : "");`,
  );
  if (!uid) {
    throw new Error(`No account named "${name}" exists.`);
  }
  return uid;
}

function userList(page: Page): Locator {
  return page
    .locator(`${CONTENT_ISLAND} .views-element-container`)
    .filter({ has: page.locator(USER_LIST_FORM) });
}

function userListRows(page: Page): Locator {
  return userList(page).locator('[data-component-id="bb_theme:list"] li[data-list-item]');
}

async function searchUserMachines(page: Page, query: string): Promise<void> {
  const field = userList(page).locator(SEARCH_TOOLBAR).locator('input[name="title"]');
  await expect(field, 'No search field on the user Machines listing').toBeVisible();
  await field.fill(query);
  await field.press('Enter');
  await page.waitForFunction(
    () => !document.querySelector('.htmx-request'),
    null,
    { timeout: 20000 },
  );
  await expect(page.locator(USER_LIST_FORM)).toBeAttached({ timeout: 20000 });
}

When('I visit my machines listing', async ({ page }) => {
  const response = await page.goto(`/user/${uidOf('north-lead')}/machines`);
  expect(response?.status() ?? 0, 'The user Machines listing did not render').toBeLessThan(400);
  await expect(page.locator(USER_LIST_FORM)).toBeAttached({ timeout: 10000 });
  await expect(userList(page).locator(SEARCH_TOOLBAR)).toBeVisible({ timeout: 10000 });
  await markDocument(page);
});

When('I search the user machines listing for {string}', async ({ page }, query: string) => {
  await searchUserMachines(page, query);
});

Then('the user Machines listing is visible', async ({ page }) => {
  await expect(page.locator(USER_LIST_FORM)).toBeAttached({ timeout: 10000 });
  await expect(userList(page).locator(SEARCH_TOOLBAR)).toBeVisible({ timeout: 10000 });
  await expect.poll(async () => await userListRows(page).count(), { timeout: 10000 }).toBeGreaterThanOrEqual(1);
});

Then('the user Machines listing shows {string}', async ({ page }, label: string) => {
  await expect(
    userList(page).locator('[data-component-id="bb_theme:list"]').getByText(label, { exact: true }),
  ).toBeVisible();
});

Then('the user Machines listing does not show {string}', async ({ page }, label: string) => {
  await expect(
    userList(page).locator('[data-component-id="bb_theme:list"]').getByText(label, { exact: true }),
  ).toHaveCount(0);
});

Then('the user Machines listing is empty', async ({ page }) => {
  await expect(page.getByText('This account has no machines.')).toBeVisible();
});

type Machine = { url: string };

let current: Machine | null = null;

function machine(name: string): Machine {
  const raw = php(
    '$m = current(\\Drupal::entityTypeManager()->getStorage("bb_machine")' +
      `->loadByProperties(["name" => "${safe(name)}"]));` +
      ' print $m ? json_encode(["url" => $m->toUrl()->toString()]) : "";',
  );
  if (!raw) {
    throw new Error(`No bb_machine named "${name}" exists in the seeded world.`);
  }
  return JSON.parse(raw) as Machine;
}

When('I click the machine {string} in the listing', async ({ page }, name: string) => {
  current = machine(name);
  await page.locator(`${CONTENT_ISLAND} [data-component-id="bb_theme:list"]`).getByRole('link', { name, exact: true }).click();
  await expect.poll(() => new URL(page.url()).pathname, { timeout: 20000 }).toBe(current.url);
  await markDocument(page);
});

Then('the page does not show the machine {string}', async ({ page }, name: string) => {
  await expect(page.locator(CONTENT_ISLAND)).not.toContainText(name);
});

When('I visit the machine {string}', async ({ page }, name: string) => {
  current = machine(name);
  const response = await page.goto(current.url);
  expect(response?.status() ?? 0, `The machine "${name}" did not render`).toBeLessThan(400);
  await markDocument(page);
});

Then('the address is the detail of the machine {string}', async ({ page }, name: string) => {
  expect(new URL(page.url()).pathname).toBe(machine(name).url);
});

When('I visit the former edit address of the machine {string}', async ({ page }, name: string) => {
  const response = await page.goto(`${machine(name).url}/edit`);
  expect(response?.status()).toBe(200);
});

Then('the machine Overview shows its host key, max parallel and current load', async ({ page }) => {
  await expect(cardRow(page, 'Identity', 'Host key')).toContainText('e2e-host', { timeout: 10000 });
  await expect(cardRow(page, 'Identity', 'Max parallel')).toBeVisible();
  await expect(cardRow(page, 'Identity', 'Current load')).toBeVisible();
});

Then('the machine has {string}', async ({ page }, places: string) => {
  await expect(zone(page, 'Tickets')).toContainText(places);
});

Then('the machine lists the ticket {string} in {string}', async ({ page }, title: string, state: string) => {
  const row = zone(page, 'Tickets').locator('[data-list-item]').filter({ hasText: title });
  await expect(row).toHaveCount(1);
  await expect(row).toContainText(new RegExp(state, 'i'));
});

Then('the machine counts {string}', async ({ page }, hidden: string) => {
  await expect(zone(page, 'Tickets')).toContainText(hidden);
});

Then('the page does not name the ticket {string}', async ({ page }, title: string) => {
  await expect(zone(page, 'Tickets')).toBeVisible();
  await expect(page.getByText(title)).toHaveCount(0);
});

After({ tags: '@machine-network' }, async () => {
  php('$m = current(\\Drupal::entityTypeManager()->getStorage("bb_machine")->loadByProperties(["name" => "forbid-assignment-host"]));' +
    ' $m->set("vpn_opt_in", FALSE)->save();');
});

After({ tags: '@machine-ssh-user' }, async () => {
  php('foreach (\\Drupal::entityTypeManager()->getStorage("bb_machine")->loadByProperties(["name" => ["forbid-assignment-host", "north-bot-runner"]]) as $m)' +
    ' { $m->set("ssh_user", "bakers")->save(); }');
});

let connectionHost: string | undefined;
let connectionMachine: { url: string; uuid: string; name: string } | undefined;

// Automation Crew's project: north-lead and the service account both see it.
function registerConnection(value?: string, owner = 'north-lead', sshUser?: string, joined?: boolean): void {
  connectionHost ??= `connection-${randomUUID()}`;
  connectionMachine = JSON.parse(php(
    '$etm = \\Drupal::entityTypeManager();' +
    `$owner = current($etm->getStorage("user")->loadByProperties(["name" => "${safe(owner)}"]));` +
    `$attrs = ["conductor_id" => "${connectionHost}", "host_key" => "${connectionHost}", "machine_label" => "${connectionHost}", "project" => "Template fixtures", "create_new" => TRUE];` +
    (value === undefined ? '' : `$attrs["connection_url"] = ${value === 'null' ? 'NULL' : `"${safe(value)}"`};`) +
    (joined === undefined ? '' : `$attrs["vpn_joined"] = ${joined ? 'TRUE' : 'FALSE'};`) +
    (sshUser === undefined ? '' : `$attrs["ssh_user"] = "${safe(sshUser)}";`) +
    '$m = \\Drupal::service("bb_core.conductor_registrar")->heartbeat($owner, $attrs)->getMachine();' +
    'print json_encode(["url" => $m->toUrl()->toString(), "uuid" => $m->uuid(), "name" => $m->label()]);',
  ));
}

When('I register a disposable connection machine with {string}', async ({ page }, url: string) => {
  registerConnection(url);
  if (new URL(page.url()).pathname === connectionMachine!.url) await page.reload();
});

When(/^my connection machine (joins|leaves) the private network$/, async ({ page }, change: string) => {
  registerConnection(undefined, undefined, undefined, change === 'joins');
  await page.reload();
});

Then('the machine offers the SSH commands:', async ({ page }, table: DataTable) => {
  await expect(page.locator('[data-component-id="bb_theme:setup_command"] code')).toHaveText(
    table.raw().map(([command]) => command.replace('<host>', `bb-${connectionHost}`)),
  );
});

Then('no SSH command shows', async ({ page }) => {
  await expect(page.locator('[data-component-id="bb_theme:setup_command"]')).toHaveCount(0);
});

When('{string} registers a disposable connection machine as the local user {string}', async ({}, owner: string, sshUser: string) => {
  registerConnection(undefined, owner, sshUser);
});

When('I open the Settings of my disposable connection machine', async ({ page }) => {
  const response = await page.goto(`${connectionMachine!.url}/settings`);
  expect(response?.status()).toBe(200);
});

Then('the Settings of my disposable connection machine are denied', async ({ page }) => {
  const response = await page.goto(`${connectionMachine!.url}/settings`);
  expect([403, 404]).toContain(response?.status());
  await expect(page.getByLabel('SSH user', { exact: true })).toHaveCount(0);
});

When('I open my disposable connection machine from the listing', async ({ page }) => {
  await page.goto(`/user/${uidOf('north-lead')}/machines`);
  await searchUserMachines(page, connectionMachine!.name);
  await page.getByRole('link', { name: connectionMachine!.name, exact: true }).click();
  await expect.poll(() => new URL(page.url()).pathname).toBe(connectionMachine!.url);
});

Then('my connection machine is denied to me', async ({ page }) => {
  const response = await page.goto(connectionMachine!.url);
  expect([403, 404]).toContain(response?.status());
  await expect(page.locator('body')).not.toContainText('ssh christian@');
});

When('my connection machine sends a heartbeat without an address', async ({ page }) => {
  registerConnection(); await page.reload();
});

Then('my connection machine API exposes {string}', async ({ page, apiClient }, expected: string) => {
  const response = await page.request.get(`/jsonapi/bb_machine/bb_machine/${connectionMachine!.uuid}`);
  expect(response.status()).toBe(200);
  expect((await response.json()).data.attributes.connection_url).toBe(expected === 'null' ? null : expected);
  await apiClient.identify('north-guest');
  await apiClient.read(`/jsonapi/bb_machine/bb_machine/${connectionMachine!.uuid}`);
  expect([403, 404]).toContain(apiClient.response!.status());
});

After({ tags: '@machine-connection' }, async () => {
  if (!connectionHost) return;
  php('$etm = \\Drupal::entityTypeManager();' +
    `foreach ($etm->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "${connectionHost}"]) as $c) { $c->delete(); }` +
    `foreach ($etm->getStorage("bb_machine")->loadByProperties(["host_key" => "${connectionHost}"]) as $m) { $m->delete(); }`);
  connectionHost = undefined; connectionMachine = undefined;
});

Then(
  'the machine Overview lists the conductor {string} with {string}',
  async ({ page }, label: string, action: string) => {
    const row = page.locator('[data-list-item], tr').filter({ hasText: label });
    await expect(row.first(), `The machine Overview lists no conductor "${label}"`).toBeVisible();
    await expect(row.first().locator('a[href*="/restart"]').filter({ hasText: action })).toBeAttached();
  },
);

Then(
  'the machine Overview lists the conductor {string} in the project {string}',
  async ({ page }, label: string, project: string) => {
    const row = page.locator('[data-list-item], tr').filter({ hasText: label }).first();
    await expect(row, `The conductor "${label}" names no project "${project}"`).toContainText(project);
  },
);

When('I open {string} on the machine', async ({ page }, name: string) => {
  await page.locator('[data-component-id="bb_theme:inspector"]').getByRole('link', { name, exact: true }).click();
});

When('I open {string} on the conductor {string}', async ({ page }, name: string, label: string) => {
  const row = page.locator('[data-list-item], tr').filter({ hasText: label }).first();
  await row.getByRole('link', { name, exact: true }).click();
});

When('I press Escape in the Restart runs dialog', async ({ page }) => {
  await page.keyboard.press('Escape');
  await expect(page.locator('#bakers-overlay dialog')).toBeHidden();
});

let restartStatus = 0;

When('I request Restart runs on the machine {string}', async ({ page }, name: string) => {
  const response = await page.goto(`${machine(name).url}/restart`);
  restartStatus = response?.status() ?? 0;
});

Then('the Restart runs address answers {int}', async ({}, status: number) => {
  expect(restartStatus).toBe(status);
});
