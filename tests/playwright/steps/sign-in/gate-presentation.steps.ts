// Device consent and its visible result.
import { Given, When, Then } from '../../bdd.fixtures';
import { type APIRequestContext, expect, type Page } from '@playwright/test';
import { markDocument } from '../../support/shell';

/** The public device client the e2e recipe seeds. */
const DEVICE_CLIENT = 'bakers-cli-device-e2e';

const GATE_CONTENT = '.gate__content';
const RESULT_TITLE = `${GATE_CONTENT} h1[data-component-id="bb_theme:text"]`;
const RESULT_BODY = `${GATE_CONTENT} p[data-component-id="bb_theme:text"]`;

let userCode = '';
let deviceCode = '';
let accessToken = '';

/** Posts the CLI's device authorization request, with any extra fields. */
async function requestDeviceCode(page: Page, extra: Record<string, string> = {}): Promise<void> {
  const response = await page.request.post('/oauth/device_authorization', {
    form: { client_id: DEVICE_CLIENT, scope: 'bb:session', ...extra },
  });
  expect(response.status(), await response.text()).toBe(200);
  ({ user_code: userCode, device_code: deviceCode } = await response.json());
  expect(userCode).toBeTruthy();
}

/** The status of an API request bearing the device's access token. */
async function deviceRequest(device: APIRequestContext): Promise<number> {
  const response = await device.get('/jsonapi/bb_workspace/bb_workspace', {
    headers: { Authorization: `Bearer ${accessToken}` },
  });
  return response.status();
}

Given('a device code was requested by the CLI', async ({ page }) => {
  await requestDeviceCode(page);
});

Given('a device code was requested by the CLI on machine {string}', async ({ page }, machine: string) => {
  await requestDeviceCode(page, { machine_label: machine });
});

Given('the viewport is {int} pixels wide', async ({ page }, width: number) => {
  await page.setViewportSize({ width, height: 800 });
});

When('I open the device verification page for that code', async ({ page }) => {
  await page.goto(`/oauth/device?user_code=${encodeURIComponent(userCode)}`);
  await markDocument(page);
});

When("I open the consent's {string} details", async ({ page }, label: string) => {
  await page.locator(GATE_CONTENT).locator('summary', { hasText: label }).click();
});

When('I confirm the device sign-in', async ({ page }) => {
  // The link filled in the code; the person compares it and only decides.
  await page.getByRole('button', { name: 'Confirm sign-in' }).click();
  await page.waitForURL('**/oauth/device?done=*');
});

Then('the device is signed in', async ({ playwright, baseURL }) => {
  // A fresh request context: no browser cookies, like the CLI itself.
  const device = await playwright.request.newContext({ baseURL, ignoreHTTPSErrors: true });
  const response = await device.post('/oauth/token', {
    form: { grant_type: 'urn:ietf:params:oauth:grant-type:device_code', client_id: DEVICE_CLIENT, device_code: deviceCode },
  });
  expect(response.status()).toBe(200);
  accessToken = (await response.json()).access_token;
  expect(await deviceRequest(device)).toBe(200);
  await device.dispose();
});

Then("the device's next request is refused", async ({ playwright, baseURL }) => {
  const device = await playwright.request.newContext({ baseURL, ignoreHTTPSErrors: true });
  expect(await deviceRequest(device)).toBe(401);
  await device.dispose();
});

When('I deny the device sign-in', async ({ page }) => {
  // The link filled in the code; the person compares it and only decides.
  await page.getByRole('button', { name: 'Deny' }).click();
  await page.waitForURL('**/oauth/device?done=*');
});

When("I follow the result's {string} action", async ({ page }, label: string) => {
  await page.locator(GATE_CONTENT).getByRole('link', { name: label }).click();
  await page.waitForLoadState('load');
});

Then('the device result offers no {string} action', async ({ page }, label: string) => {
  await expect(page.locator(GATE_CONTENT).getByRole('link', { name: label })).toHaveCount(0);
});

Then('the consent names the requesting client', async ({ page }) => {
  await expect(page.locator(GATE_CONTENT).getByText(/wants to sign in/)).toBeVisible();
});

Then('the consent names the machine {string}', async ({ page }, machine: string) => {
  await expect(page.locator(GATE_CONTENT).getByText(` on ${machine} wants to sign in`)).toBeVisible();
});

Then('the device code field shows that code', async ({ page }) => {
  await expect(page.getByLabel('Device code')).toHaveValue(userCode);
  await expect(page.getByText('Compare with the code in your terminal.')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Confirm sign-in' })).toBeVisible();
});

Then('the consent lists the membership {string} below its workspace', async ({ page }, membership: string) => {
  // Each membership is its own line; the nearest non-team line above heads it.
  const line = page.locator(GATE_CONTENT).getByText(membership, { exact: true });
  await expect(line).toBeVisible();
  await expect(line.locator("xpath=preceding-sibling::p[not(starts-with(normalize-space(.), 'Team '))][1]")).toHaveText(/^Workspace /);
});

Then('the consent says in plain words what confirming grants', async ({ page }) => {
  await expect(page.locator(GATE_CONTENT).getByText(/^If you confirm, the device can do everything you can do/)).toBeVisible();
  // The raw scope stays behind the collapsed technical details.
  const details = page.locator(GATE_CONTENT).locator('details:not([open])', { hasText: 'Technical details' });
  await expect(details).toContainText('bb:session');
  await expect(details.getByText('bb:session')).toBeHidden();
});

Then('the page does not overflow horizontally', async ({ page }) => {
  const { scrollWidth, clientWidth } = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
  }));
  expect(scrollWidth - clientWidth).toBeLessThanOrEqual(1);
});

Then('the device result says {string}', async ({ page }, text: string) => {
  await expect(page.locator(RESULT_BODY)).toContainText(text);
});

Then('the device result message is visible', async ({ page }) => {
  await expect(page.locator(RESULT_TITLE)).toBeVisible();
  await expect(page.locator(RESULT_BODY)).toBeVisible();
});

// Readable result text on a narrow screen is visibility, not a pixel-style contract.
Then('the device result title is not clipped', async ({ page }) => {
  const title = page.locator(RESULT_TITLE);
  const fits = await title.evaluate(el => el.scrollWidth <= el.clientWidth + 1);
  expect(fits).toBe(true);
  const titleBox = await title.boundingBox();
  const contentBox = await page.locator(GATE_CONTENT).boundingBox();
  expect(titleBox && contentBox && titleBox.x + titleBox.width <= contentBox.x + contentBox.width + 1).toBe(true);
});
