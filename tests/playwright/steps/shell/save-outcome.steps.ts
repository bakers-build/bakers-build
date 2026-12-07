import { Then, When } from '../../bdd.fixtures';
import { expect, type Route } from '@playwright/test';

/**
 * How a save reports its outcome (the action pattern's *Reporting a save*): a
 * confirmation is the page's toast, a refusal an error bar at the form, a
 * request that got no answer "Not saved. Try again." at the form.
 */

Then('a toast confirms {string}', async ({ page }, text: string) => {
  const toast = page.locator('#messages-status');
  await expect(toast).toHaveText(text);
  await expect(toast).toHaveAttribute('role', 'status');
});

// Spoken once: by the toast (role=status) or the error bar (role=alert), never
// a second time through core's live region.
Then('the screen reader hears {string}', async ({ page }, text: string) => {
  await expect(page.locator(':is([role="status"], [role="alert"])', { hasText: text }).first()).toBeAttached();
  const live = page.locator('#drupal-live-announce');
  if (await live.count()) {
    await expect(live).not.toContainText(text);
  }
});

// One POST only: the scenario's later saves reach the server again.
When('the next save on this page fails on the server', async ({ page }) => {
  const fail = async (route: Route) => {
    if (route.request().method() !== 'POST') {
      await route.continue();
      return;
    }
    await page.unroute('**/*', fail);
    await route.fulfill({ status: 500, contentType: 'text/html', body: 'Server error' });
  };
  await page.route('**/*', fail);
});

Then('the form says {string}', async ({ page }, text: string) => {
  const bar = page.locator('form [data-island-failure]');
  await expect(bar).toContainText(text);
  await expect(page.locator('form [data-island-failure] [role="alert"], form [data-island-failure][role="alert"]')).toHaveCount(1);
});
