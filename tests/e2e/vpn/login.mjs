// Signs a persona in and confirms its device: node login.mjs <one-time login URL> <register URL> <Headscale IP>.
// Prints the page Headscale ends on.
import { createRequire } from 'node:module';

const { chromium } = createRequire(new URL('../../playwright/package.json', import.meta.url))('@playwright/test');
const [login, register, headscale] = process.argv.slice(2);
// Outside DDEV's network nothing resolves the Headscale container's name.
const browser = await chromium.launch({
  args: [`--host-resolver-rules=MAP ${new URL(register).hostname} ${headscale}`],
});
try {
  // The local certificate authority is not in the browser's trust store.
  const page = await browser.newPage({ ignoreHTTPSErrors: true });
  await page.goto(login);
  const sent = page.waitForRequest((request) => request.url().includes('/oauth/authorize'));
  await page.goto(register);
  const authorize = new URL((await sent).url()).searchParams;
  console.log(`pkce=${authorize.get('code_challenge_method')} redirect=${authorize.get('redirect_uri')}`);
  const confirm = page.getByRole('button', { name: /confirm/i });
  await confirm.click({ timeout: 15000 }).catch(async (error) => {
    console.log(`${page.url().split('?')[0]}: ${(await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300)}`);
    throw error;
  });
  await page.waitForLoadState();
  console.log((await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300));
} finally {
  await browser.close();
}
