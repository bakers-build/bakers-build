// Steps for a project without a team: its badge, and who is refused it.
import { Then } from '../../bdd.fixtures';
import { expect } from '@playwright/test';
import { php } from '../../support/drush';
import { safe } from '../../support/listing';
import { CONTENT_ISLAND } from '../../support/shell';

const LIST_ITEM = '[data-component-id="bb_theme:list-item"]';
const PAGE_HEADER = '[data-component-id="bb_theme:page_header"]';

function projectUrl(name: string): string {
  const url = php(
    '$e = current(\\Drupal::entityTypeManager()->getStorage("bb_project")' +
      `->loadByProperties(["name" => "${safe(name)}"])); print $e ? $e->toUrl()->toString() : "";`,
  );
  expect(url, `No bb_project named "${name}"`).not.toBe('');
  return url;
}

/** The URL of the group a project belongs to. */
function groupUrlOf(name: string): string {
  const url = php(
    '$e = current(\\Drupal::entityTypeManager()->getStorage("bb_project")' +
      `->loadByProperties(["name" => "${safe(name)}"])); print $e ? $e->get("group_id")->entity->toUrl()->toString() : "";`,
  );
  expect(url, `No group holds a bb_project named "${name}"`).not.toBe('');
  return url;
}

function uidOf(account: string): string {
  const uid = php(
    '$a = current(\\Drupal::entityTypeManager()->getStorage("user")' +
      `->loadByProperties(["name" => "${safe(account)}"])); print $a ? $a->id() : "";`,
  );
  expect(uid, `No account named "${account}"`).not.toBe('');
  return uid;
}

Then('the projects list marks {string} as private', async ({ page }, name: string) => {
  const row = page.locator(CONTENT_ISLAND).locator(LIST_ITEM).filter({ hasText: name });
  await expect(row.getByText('Private', { exact: true })).toBeVisible();
});

Then('the page header marks the project as private', async ({ page }) => {
  await expect(page.locator(PAGE_HEADER).getByText('Private', { exact: true })).toBeVisible();
});

Then('{string} neither lists nor opens the project {string}', async ({ page, authProvider }, account: string, name: string) => {
  const url = projectUrl(name);
  await authProvider.login(page, uidOf(account));
  const group = groupUrlOf(name);
  // The Projects list, the group's Overview zone and its Projects tab.
  for (const listing of ['/bakers/projects', group, `${group}/projects`]) {
    const list = await page.goto(listing);
    if ((list?.status() ?? 0) < 400) {
      await expect(page.locator(CONTENT_ISLAND)).not.toContainText(name);
    }
  }
  const response = await page.goto(url);
  expect(response?.status(), `${account} opened the private project`).toBe(403);
});
