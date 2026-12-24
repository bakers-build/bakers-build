// <login-url> <out>: signs in through a Drupal one-time login link and saves the browser state
// as the Playwright storage state that designbook.config.yml `sessions:` names. Runs in the
// ticket VM from the theme directory, whose node_modules carry Playwright; the browser is the kit's
// (PLAYWRIGHT_BROWSERS_PATH, WORKFLOW.md › bb-phase-provision).
import { mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname } from 'node:path';

const [loginUrl, out] = process.argv.slice(2);
const { chromium } = createRequire(`${process.cwd()}/`)('playwright');
const browser = await chromium.launch();
try {
  const context = await browser.newContext();
  const response = await (await context.newPage()).goto(loginUrl);
  const signedIn = (await context.cookies()).some((cookie) => /^S?SESS/.test(cookie.name));
  if (!response?.ok() || !signedIn) {
    throw new Error(`No session after ${new URL(loginUrl).pathname.split('/').slice(0, 3).join('/')}: HTTP ${response?.status()}`);
  }
  mkdirSync(dirname(out), { recursive: true });
  await context.storageState({ path: out });
  console.log(out);
} finally {
  await browser.close();
}
