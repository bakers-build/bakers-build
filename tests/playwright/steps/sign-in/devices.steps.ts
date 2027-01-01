// The account's Devices page: list, sign-out and owner-only access.
import type { Page } from '@playwright/test';
import { createBdd } from 'playwright-bdd';
import { expect, test } from '../../bdd.fixtures';
import { php } from '../../support/drush';
import { uidOf } from '../../support/shell';

const { Then, When, After } = createBdd(test);

let status: number | undefined;

// A failed scenario leaves its device signed in, which a retry would list twice.
After({ tags: '@feature:devices' }, () => {
  php(
    '$s = \\Drupal::entityTypeManager()->getStorage("oauth2_token");' +
      '$s->delete($s->loadByProperties(["bb_device_name" => "e2e-lost-laptop"]));',
  );
});

const row = (page: Page, machine: string) => page.locator('li', { hasText: machine }).filter({ has: page.getByRole('link', { name: 'Sign out' }) });

When('I open the devices page of {string}', async ({ page }, account: string) => {
  status = (await page.goto(`/user/${uidOf(account)}/devices`))?.status();
});

Then('the devices page is denied', () => {
  expect(status).toBe(403);
});

Then('the device {string} is listed', async ({ page }, machine: string) => {
  await expect(row(page, machine)).toContainText('Signed in');
});

When('I sign out the device {string}', async ({ page }, machine: string) => {
  await row(page, machine).getByRole('link', { name: 'Sign out' }).click();
  const dialog = page.locator('dialog[open]');
  await expect(dialog).toContainText('Your other devices stay signed in.');
  await dialog.getByRole('button', { name: 'Sign out' }).click();
});

Then('the device {string} is not listed', async ({ page }, machine: string) => {
  await expect(page.getByRole('heading', { level: 1, name: 'Devices' })).toBeVisible();
  await expect(row(page, machine)).toHaveCount(0);
});
