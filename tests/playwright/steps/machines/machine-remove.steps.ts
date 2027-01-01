// An owner or a workspace admin removes a machine; others are refused.
import { Given, When, Then, test } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { lastLine } from '../../support/disposable-ticket';
import { safe } from '../../support/listing';
import { php } from '../../support/drush';
const { After } = createBdd(test);

type Throwaway = { host: string; url: string; runner: string; name: string };

// Per page, so parallel workers never share or clean up another's machine.
const throwaways = new WeakMap<Page, Map<string, Throwaway>>();

function throwaway(page: Page, name: string): Throwaway {
  const found = throwaways.get(page)?.get(name);
  if (!found) {
    throw new Error(`No throwaway machine "${name}" was created in this scenario.`);
  }
  return found;
}

function createThrowaway(page: Page, owner: string, name: string, status: string, holdsTicket: boolean): void {
  const host = `remove-${randomUUID()}`;
  const label = `${safe(name)} ${host.slice(-8)}`;
  const out = lastLine([
    '$etm = \\Drupal::entityTypeManager();',
    `$u = current($etm->getStorage("user")->loadByProperties(["name" => "${safe(owner)}"]));`,
    '$p = current($etm->getStorage("bb_project")->loadByProperties(["key" => "BB"]));',
    `$m = $etm->getStorage("bb_machine")->create(["name" => "${label}", "host_key" => "${host}", "max_parallel" => 1, "owner_user_id" => $u->id()]); $m->save();`,
    `$c = $etm->getStorage("bb_conductor")->create(["conductor_id" => "${host}", "label" => "${label} runner", "owner_user_id" => $u->id(), "machine" => $m->id(), "project_id" => $p->id(), "status" => "${safe(status)}"]); $c->save();`,
    // A ticket on the runner is history: the machine can only be disabled.
    holdsTicket
      ? `$etm->getStorage("bb_ticket")->create(["project_id" => $p->id(), "title" => "${host}", "workflow" => "bb_work", "conductor_id" => $c->id()])->save();`
      : '',
    'print $m->toUrl()->toString() . "|" . $c->label();',
  ].join(' '));
  const [url, runner] = out.split('|');
  if (!url?.startsWith('/user/') || !runner) {
    throw new Error(`Creating the throwaway machine failed: ${out}`);
  }
  const map = throwaways.get(page) ?? new Map<string, Throwaway>();
  map.set(name, { host, url, runner, name: label });
  throwaways.set(page, map);
}

Given('{string} owns a throwaway machine {string} with an {word} runner', async ({ page }, owner: string, name: string, status: string) => {
  createThrowaway(page, owner, name, status, false);
});

Given('{string} owns a throwaway machine {string} with an {word} runner that holds a ticket', async ({ page }, owner: string, name: string, status: string) => {
  createThrowaway(page, owner, name, status, true);
});

When('the runner of the throwaway machine {string} goes offline', async ({ page }, name: string) => {
  php(`foreach (\\Drupal::entityTypeManager()->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "${throwaway(page, name).host}"]) as $c) { $c->set("status", "offline")->save(); }`);
});

// The first answer of the opened address, before any redirect is followed.
const answers = new WeakMap<Page, { status: number; location: string }>();

When('I open {string} of the throwaway machine {string}', async ({ page }, operation: string, name: string) => {
  const response = await page.goto(`${throwaway(page, name).url}/${operation}`);
  let request = response?.request();
  while (request?.redirectedFrom()) request = request.redirectedFrom()!;
  const first = await request?.response();
  answers.set(page, { status: first?.status() ?? 0, location: (await first?.headerValue('location')) ?? '' });
});

When('I open the page of the throwaway machine {string}', async ({ page }, name: string) => {
  await page.goto(throwaway(page, name).url);
});

Then('the address is the page of the throwaway machine {string}', async ({ page }, name: string) => {
  await expect.poll(() => new URL(page.url()).pathname).toBe(throwaway(page, name).url);
});

async function runnerRow(page: Page, name: string) {
  const { url, runner } = throwaway(page, name);
  await page.goto(url);
  const row = page.locator('li[data-list-item]').filter({ hasText: runner });
  await expect(row).toBeVisible();
  return row;
}

Then('the throwaway machine {string} marks its runner as {string}', async ({ page }, name: string, badge: string) => {
  await expect((await runnerRow(page, name)).getByText(badge, { exact: true })).toBeVisible();
});

Then('the throwaway machine {string} marks its runner as {string} alone', async ({ page }, name: string, badge: string) => {
  const row = await runnerRow(page, name);
  await expect(row.getByText(badge, { exact: true })).toBeVisible();
  await expect(row.getByText(/^(Machine d|D)isabled$/)).toHaveCount(0);
});

Then('the address answers {int}', async ({ page }, status: number) => {
  expect(answers.get(page)?.status).toBe(status);
});

Then('the address redirects to sign-in', async ({ page }) => {
  const answer = answers.get(page);
  expect(answer?.status).toBe(302);
  expect(answer?.location).toContain('/user/login');
});

Then('the confirmation names the runner of {string} as in use', async ({ page }, name: string) => {
  const main = page.locator('main');
  await expect(main.getByText('is in use', { exact: false })).toBeVisible();
  await expect(main.getByText(throwaway(page, name).runner, { exact: true })).toBeVisible();
  await expect(main.locator('[type="submit"]')).toHaveCount(0);
});

Then('the confirmation names the runner of {string}', async ({ page }, name: string) => {
  await expect(page.locator('main').getByText(throwaway(page, name).runner, { exact: true })).toBeVisible();
});

Then('the confirmation refuses the delete and offers {string}', async ({ page }, link: string) => {
  const main = page.locator('main');
  await expect(main.getByText("can't be deleted", { exact: false })).toBeVisible();
  await expect(main.locator('[type="submit"]')).toHaveCount(0);
  await expect(main.getByRole('link', { name: link, exact: true })).toBeVisible();
});

When('I follow {string} in the confirmation', async ({ page }, link: string) => {
  await page.locator('main').getByRole('link', { name: link, exact: true }).click();
  await page.waitForLoadState('domcontentloaded');
});

When('I confirm with {string}', async ({ page }, label: string) => {
  await page.locator('main').getByRole('button', { name: label, exact: true }).click();
  await page.waitForLoadState('domcontentloaded');
});

Then('the Machines listing does not show the throwaway machine {string}', async ({ page }, name: string) => {
  await expect.poll(() => new URL(page.url()).pathname, { timeout: 20000 }).toMatch(/^\/user\/\d+\/machines$/);
  await expect(page.locator('main').getByText(throwaway(page, name).name, { exact: true })).toHaveCount(0);
});

Then('the Machines listing marks the throwaway machine {string} as {string}', async ({ page }, name: string, badge: string) => {
  const { url, name: label } = throwaway(page, name);
  await page.goto(url.replace(/\/machine\/\d+$/, '/machines'));
  const row = page.locator('li[data-list-item]').filter({ hasText: label });
  await expect(row).toBeVisible();
  await expect(row.getByText(badge, { exact: true })).toBeVisible();
});

After({ tags: '@machine-remove' }, async ({ page }) => {
  const map = throwaways.get(page);
  if (!map) return;
  for (const { host } of map.values()) {
    php('$etm = \\Drupal::entityTypeManager();' +
      `foreach ($etm->getStorage("bb_ticket")->loadByProperties(["title" => "${host}"]) as $t) { $t->delete(); }` +
      `foreach ($etm->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "${host}"]) as $c) { $c->delete(); }` +
      `foreach ($etm->getStorage("bb_machine")->loadByProperties(["host_key" => "${host}"]) as $m) { $m->delete(); }`);
  }
  throwaways.delete(page);
});
