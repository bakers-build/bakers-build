// The shared preview server: a real frpc in the runner container logs in to the
// stack's frps through nginx (8082) and shares a header-echo app; the browser
// reaches *.PREVIEW_DOMAIN on nginx (8081), where the gate decides. The ticket,
// its runner and the cleanup come from the link entry steps.
import { Given, When, Then } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { test } from '../../bdd.fixtures';
import { php } from '../../support/drush';
import { answer, subject } from '../tickets/ticket-link-entry.steps';
import { spawn } from 'node:child_process';
import type { ChildProcess } from 'node:child_process';
import { createServer } from 'node:http';
import type { Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const { After } = createBdd(test);

const domain = () => process.env.PREVIEW_DOMAIN ?? 'preview.test';
const GATE_PORT = 8081;

type Preview = { token: string; host?: string; echo?: Server; frpc: ChildProcess[] };
const previews = new WeakMap<Page, Preview>();

function preview(page: Page): Preview {
  const found = previews.get(page);
  if (!found) throw new Error('The runner has no preview token in this scenario.');
  return found;
}

/** Runs PHP with `$c` as the scenario's runner and `$t` as its ticket. */
function onRunner(page: Page, code: string): string {
  return php([
    '$etm = \\Drupal::entityTypeManager();',
    `$c = current($etm->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "${subject(page).conductor}"]));`,
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${subject(page).ticket}");`,
    '$names = \\Drupal::service("Drupal\\bb_addon\\Preview\\PreviewNames");',
    code,
  ].join(' ')).split('\n').pop()!.trim();
}

/** The assigned host of a link on the scenario's runner. */
function assignedHost(page: Page, key: string): string {
  return `${onRunner(page, `print $names->assigned($c, $t, "${key}");`)}.${domain()}`;
}

/** A local app that answers with the request headers it received. */
async function echoApp(page: Page): Promise<number> {
  const server = createServer((request, response) => {
    response.writeHead(200, { 'Content-Type': 'application/json' }).end(JSON.stringify(request.headers));
  });
  preview(page).echo = server;
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  return (server.address() as AddressInfo).port;
}

type Proxy = { name: string; type: 'http' | 'tcp'; subdomain?: string; remotePort?: number };

/**
 * Starts frpc with the token and proxies, and waits until it reports on each:
 * `start proxy success` or `[name] start error: <reason>`, or a failed login.
 */
async function frpc(page: Page, token: string, proxies: Proxy[], localPort = 1): Promise<string> {
  const dir = mkdtempSync(join(tmpdir(), 'frpc-'));
  const config = [
    'serverAddr = "nginx"',
    'serverPort = 8082',
    'transport.protocol = "websocket"',
    'loginFailExit = true',
    `metadatas.token = ${JSON.stringify(token)}`,
    ...proxies.flatMap((proxy) => [
      '[[proxies]]',
      `name = "${proxy.name}"`,
      `type = "${proxy.type}"`,
      `localPort = ${localPort}`,
      ...(proxy.subdomain ? [`subdomain = "${proxy.subdomain}"`] : []),
      ...(proxy.remotePort ? [`remotePort = ${proxy.remotePort}`] : []),
    ]),
  ].join('\n');
  writeFileSync(join(dir, 'frpc.toml'), config);
  // frpc honours http_proxy and ignores no_proxy; the stack is reached directly.
  const env = { ...process.env, http_proxy: '', https_proxy: '', HTTP_PROXY: '', HTTPS_PROXY: '' };
  const child = spawn('frpc', ['-c', join(dir, 'frpc.toml')], { env });
  preview(page).frpc.push(child);
  let log = '';
  child.stdout?.on('data', (chunk) => (log += chunk));
  child.stderr?.on('data', (chunk) => (log += chunk));
  const settled = () => /login to the server failed/.test(log)
    || proxies.every((proxy) => new RegExp(`\\[${proxy.name}\\] (start proxy success|start error)`).test(log));
  await expect.poll(settled, { timeout: 20_000, message: `frpc did not report on its proxies:\n${log}` }).toBe(true);
  return log;
}

After({ tags: '@feature:preview-server' }, async ({ page }) => {
  const found = previews.get(page);
  previews.delete(page);
  found?.frpc.forEach((child) => child.kill());
  found?.echo?.close();
  found?.echo?.closeAllConnections();
});

Given("the ticket's runner has a preview token", async ({ page }) => {
  previews.set(page, { token: '', frpc: [] });
  preview(page).token = onRunner(page, 'print $names->issueToken($c);');
  expect(preview(page).token).toMatch(/^[A-Za-z0-9_-]{43}$/);
});

Given('the runner shares the preview of its login link', async ({ page }) => {
  const host = (preview(page).host = assignedHost(page, 'login'));
  const port = await echoApp(page);
  const log = await frpc(page, preview(page).token, [{ name: 'web', type: 'http', subdomain: host.split('.')[0] }], port);
  expect(log).toContain('[web] start proxy success');
});

When('the runner answers with its preview at {string}', async ({ page }, path: string) => {
  answer(page, 'done', `[Open the preview](<http://${preview(page).host}:${GATE_PORT}${path}>)`);
});

Then('I land on the preview at {string}', async ({ page }, path: string) => {
  await expect(page).toHaveURL(`http://${preview(page).host}:${GATE_PORT}${path}`, { timeout: 20_000 });
});

Then('the preview app received no credentials and no gate cookie', async ({ page }) => {
  const headers = JSON.parse((await page.locator('body').innerText()).trim()) as Record<string, string>;
  expect(headers.host).toBe(preview(page).host);
  expect(headers.authorization).toBeUndefined();
  expect(headers.cookie ?? '').not.toContain('bakers_preview');
});

Then('the preview is marked noindex', async ({ page }) => {
  // From the page: Chromium resolves the preview host, and the request carries the gate cookie.
  const [status, robots] = await page.evaluate(async () => {
    const response = await fetch(location.href, { redirect: 'manual' });
    return [response.status, response.headers.get('x-robots-tag')] as const;
  });
  expect(status).toBe(200);
  expect(robots).toContain('noindex');
});

When('I open the preview at {string} without signing in', async ({ page }, path: string) => {
  await page.context().clearCookies();
  await page.goto(`http://${preview(page).host}:${GATE_PORT}${path}`);
});

Then('I am sent to the entry point of the preview to sign in', async ({ page, baseURL }) => {
  await expect(page).toHaveURL(/\/user\/login/);
  const url = new URL(page.url());
  expect(url.origin).toBe(new URL(baseURL!).origin);
  expect(decodeURIComponent(url.search)).toContain(`/_preview/enter/${preview(page).host}`);
});

Then('a runner with the token {string} is refused at login', async ({ page }, token: string) => {
  const log = await frpc(page, token, [{ name: 'web', type: 'http', subdomain: assignedHost(page, 'login').split('.')[0] }]);
  expect(log).toContain('unknown or revoked token');
});

When("the runner's preview token is revoked", async ({ page }) => {
  onRunner(page, '$names->revokeToken($c); print "OK";');
});

Then('the runner is refused at login', async ({ page }) => {
  const log = await frpc(page, preview(page).token, [{ name: 'web', type: 'http', subdomain: assignedHost(page, 'login').split('.')[0] }]);
  expect(log).toContain('unknown or revoked token');
});

Then('the runner cannot share the name {string}', async ({ page }, name: string) => {
  const log = await frpc(page, preview(page).token, [{ name: 'free', type: 'http', subdomain: name }]);
  expect(log).toContain('[free] start error: the name is not assigned to this runner');
});

Then("the runner cannot share another runner's name for the link", async ({ page }) => {
  // The same ticket and link on another runner: a name the server would assign to that runner.
  const label = onRunner(page, '$o = $c->createDuplicate(); print $names->label($t->getIdentifier(), \\Drupal::service("uuid")->generate(), $t->uuid(), "login");');
  const log = await frpc(page, preview(page).token, [{ name: 'other', type: 'http', subdomain: label }]);
  expect(log).toContain('[other] start error: the name is not assigned to this runner');
});

Then('the runner cannot share a TCP port', async ({ page }) => {
  const log = await frpc(page, preview(page).token, [{ name: 'raw', type: 'tcp', remotePort: 6000 }]);
  expect(log).toContain('[raw] start error: only http proxies');
});

Then('the runner shares {int} of {int} previews over its route limit of {int}', async ({ page }, shared: number, asked: number, limit: number) => {
  const proxies = Array.from({ length: asked }, (_, index) => ({
    name: `p${index}`, type: 'http' as const, subdomain: assignedHost(page, `k${index}`).split('.')[0],
  }));
  const log = await frpc(page, preview(page).token, proxies);
  expect(log.match(/start proxy success/g) ?? []).toHaveLength(shared);
  expect(log.match(/start error: route limit reached/g) ?? []).toHaveLength(asked - limit);
});
