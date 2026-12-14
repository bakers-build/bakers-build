import { Given, When, Then } from '../../bdd.fixtures';
import { expect } from '@playwright/test';
import { Drush, php } from '../../support/drush';

// The proxy's own credentials: no Drupal account has them.
const PROXY_AUTHORIZATION = `Basic ${Buffer.from('proxy-user:proxy-pass').toString('base64')}`;
const headers = { Authorization: PROXY_AUTHORIZATION };

Given('a protecting proxy forwards Basic credentials that match no account', async ({ page }) => {
  await page.context().setExtraHTTPHeaders(headers);
});

Then('{string} answers {int} without a redirect', async ({ page }, path: string, status: number) => {
  const response = await page.request.get(path, { headers, maxRedirects: 0 });
  expect(response.status()).toBe(status);
});

Then('{string} redirects once to sign-in', async ({ page }, path: string) => {
  const response = await page.request.get(path, { headers, maxRedirects: 0 });
  expect(response.status()).toBe(302);
  const login = new URL(response.headers().location, response.url());
  expect(login.pathname).toBe('/user/login');
  expect(login.searchParams.get('destination')).toBe(path);
  const target = await page.request.get(login.href, { headers, maxRedirects: 0 });
  expect(target.status()).toBe(200);
});

When('I follow a one-time login for {string} to {string}', async ({ page, baseURL }, account: string, path: string) => {
  const uid = php(`$a = current(\\Drupal::entityTypeManager()->getStorage("user")->loadByProperties(["name" => "${account}"])); print $a ? $a->id() : "";`);
  expect(uid, `no account named ${account}`).not.toBe('');
  const origin = new URL(baseURL!).origin;
  await page.goto(Drush.exec(`uli --uid=${uid} --no-browser --uri=${origin} ${path}`).trim());
});
