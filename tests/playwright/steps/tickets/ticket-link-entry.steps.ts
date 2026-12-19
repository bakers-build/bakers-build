// The ticket's link entry point: a disposable runner (a copy of the BB
// project's seeded runner, so the same owner serves it) runs the `links`
// addon; the scenario answers its inbox message the way a real runner does in
// its next tick, while the link page polls for that answer.
import { Given, When, Then } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { expect } from '@playwright/test';
import type { ElementHandle, Page, Response } from '@playwright/test';
import { test } from '../../bdd.fixtures';
import { php } from '../../support/drush';
import { randomUUID } from 'node:crypto';
import { createServer } from 'node:http';
import type { Server } from 'node:http';
import type { AddressInfo } from 'node:net';

const { After } = createBdd(test);

/** One addon row per scenario, so parallel scenarios never remove each other's. */
const linksDefinition = (version: string) => ({
  name: 'links',
  version,
  contract: 2,
  label: 'Links',
  messages: {
    login: {
      label: 'Log in to the preview',
      access: 'update',
      input: {
        type: 'object',
        required: ['user'],
        properties: {
          user: { type: 'string', enum: ['north-lead'], enumLabels: { 'north-lead': 'Northside lead' } },
        },
      },
    },
  },
});

type Subject = { ticket: string; url: string; conductor: string; version: string; response?: Response | null; target?: string; region?: ElementHandle; slow?: { server: Server; requests: number } };

const disposable = new WeakMap<Page, Subject>();

export function subject(page: Page): Subject {
  const found = disposable.get(page);
  if (!found) throw new Error('No disposable link ticket was created in this scenario.');
  return found;
}

/** A PHP expression decoding the value from JSON, free of drush quoting issues. */
function jsonLiteral(value: unknown): string {
  return `base64_decode("${Buffer.from(JSON.stringify(value)).toString('base64')}")`;
}

function createTicket(page: Page, status: 'online' | 'offline'): void {
  // Registered before anything can fail, so the After hook always removes the runner.
  const unique = randomUUID();
  const conductor = `e2e-links-${unique}`;
  // Never a real conductor release.
  const version = `0.0.0-e2e.${unique}`;
  disposable.set(page, { ticket: '', url: '', conductor, version });
  const output = php([
    '$etm = \\Drupal::entityTypeManager();',
    '$p = current($etm->getStorage("bb_project")->loadByProperties(["key" => "BB"]));',
    'if (!$p) { print "NO_PROJECT"; return; }',
    '$seeded = current($etm->getStorage("bb_conductor")->loadByProperties(["project_id" => $p->id()]));',
    'if (!$seeded) { print "NO_CONDUCTOR"; return; }',
    `$c = $seeded->createDuplicate(); $c->set("conductor_id", "${conductor}")->set("label", "${conductor}")->set("status", "${status}")->save();`,
    `$t = $etm->getStorage("bb_ticket")->create(["project_id" => $p->id(), "title" => "Link entry ${Date.now()}", "workflow" => "bb_work", "state" => "working", "conductor_id" => $c->id()]);`,
    '$t->save();',
    '$ws = $p->getGroup()?->getWorkspace();',
    'if (!$ws) { print "NO_WORKSPACE"; return; }',
    `$a = $etm->getStorage("bb_addon")->create(["workspace_id" => $ws->id(), "name" => "links", "version" => "${version}", "contract" => 2, "definition" => ${jsonLiteral(linksDefinition(version))}]);`,
    '$a->addConductor($c)->save();',
    'print $t->uuid() . "|" . $t->toUrl()->toString();',
  ].join(' '));
  if (!output.includes('|')) throw new Error(`The disposable link ticket did not settle: "${output}".`);
  const [ticket, url] = output.split('\n').pop()!.split('|');
  disposable.set(page, { ticket, url, conductor, version });
}

/** Runs PHP with `$m` as the ticket's newest link message. */
function withMessage(page: Page, code: string): void {
  const out = php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${subject(page).ticket}");`,
    '$s = \\Drupal::entityTypeManager()->getStorage("bb_inbox_message");',
    '$ids = $s->getQuery()->accessCheck(FALSE)->condition("ticket_id", $t->id())->sort("id", "DESC")->range(0, 1)->execute();',
    'if (!$ids) { print "NO_MESSAGE"; return; }',
    '$m = $s->load(reset($ids));',
    code,
    '$v = $m->validate(); if (count($v)) { print "INVALID " . $v[0]->getMessage(); return; }',
    '$m->save(); print "OK";',
  ].join(' '));
  if (!out.endsWith('OK')) throw new Error(`The runner could not write the link message: "${out}".`);
}

/** Writes status and answer as the runner would. */
export function answer(page: Page, status: 'running' | 'done' | 'failed', markdown?: string): void {
  const result = markdown === undefined ? 'NULL' : `["markdown" => json_decode(${jsonLiteral(markdown)})]`;
  withMessage(page, `$m->setResult("${status}", ${result});`);
}

/** The ticket page itself, so the link leads somewhere the browser can load. */
function linkTarget(page: Page, baseURL: string | undefined): string {
  return (subject(page).target = new URL(`${subject(page).url}?link-opened=1`, baseURL).toString());
}

// The preview-server feature reuses the disposable link ticket and its cleanup.
After({ tags: '@feature:ticket-link-entry or @feature:preview-server' }, async ({ page }) => {
  const found = disposable.get(page);
  disposable.delete(page);
  if (!found) return;
  found.slow?.server.close();
  found.slow?.server.closeAllConnections();
  php([
    '$etm = \\Drupal::entityTypeManager();',
    `$c = current($etm->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "${found.conductor}"]));`,
    'if ($c) { foreach ($etm->getStorage("bb_ticket")->loadByProperties(["conductor_id" => $c->id()]) as $t) { $s = $etm->getStorage("bb_inbox_message"); $s->delete($s->loadByProperties(["ticket_id" => $t->id()])); $t->delete(); } }',
    `foreach ($etm->getStorage("bb_addon")->loadByProperties(["name" => "links", "version" => "${found.version}"]) as $a) { $a->delete(); }`,
    'if ($c) { $c->delete(); }',
  ].join(' '));
});

Given('a disposable link ticket whose runner is online', async ({ page }) => {
  createTicket(page, 'online');
});

Given('a disposable link ticket whose runner is offline', async ({ page }) => {
  createTicket(page, 'offline');
});

const entryUrl = (page: Page, user: string) => `${subject(page).url}/link/login?user=${encodeURIComponent(user)}`;

When("I open the ticket's login link for {string}", async ({ page }, user: string) => {
  subject(page).response = await page.goto(entryUrl(page, user));
});

When("I open the ticket's link {string}", async ({ page }, key: string) => {
  subject(page).response = await page.goto(`${subject(page).url}/link/${key}`);
});

When('the runner starts on the link', async ({ page }) => {
  answer(page, 'running');
});

When('the runner answers with a link', async ({ page, baseURL }) => {
  answer(page, 'done', `[Log in to the preview](<${linkTarget(page, baseURL)}>)`);
});

When('the runner answers with a link that needs {int} seconds to load', async ({ page }, seconds: number) => {
  // A real server: Playwright routes do not see the target of a redirect.
  const server = createServer((request, response) => {
    if (request.url !== '/slow') {
      response.writeHead(404).end();
      return;
    }
    slow.requests++;
    setTimeout(() => response.writeHead(200, { 'Content-Type': 'text/html' }).end('<h1>Opened</h1>'), seconds * 1000);
  });
  const slow = (subject(page).slow = { server, requests: 0 });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  const target = (subject(page).target = `http://127.0.0.1:${(server.address() as AddressInfo).port}/slow`);
  answer(page, 'done', `[Log in to the preview](<${target}>)`);
});

When('the runner answers with a local-only link', async ({ page, baseURL }) => {
  answer(page, 'done', `[Log in to the preview](<${linkTarget(page, baseURL)}>)\n\n_local only — no tunnel runs_`);
});

When('the runner fails with {string}', async ({ page }, reason: string) => {
  answer(page, 'failed', reason);
});

When('the runner leaves the request unanswered for {int} seconds', async ({ page }, seconds: number) => {
  withMessage(page, `$m->set("created", time() - ${seconds});`);
});

When('I choose {string} on the link page', async ({ page }, label: string) => {
  await page.getByRole('link', { name: label }).click();
});

Then('I land on the link the runner answered with', async ({ page }) => {
  await expect(page).toHaveURL(subject(page).target!, { timeout: 15_000 });
});

Then('the link was asked for once', async ({ page }) => {
  expect(subject(page).slow!.requests).toBe(1);
});

Then('the link is being generated with the status {string}', async ({ page }, status: string) => {
  await expect(page.getByRole('heading', { level: 1, name: 'Link is being generated', exact: true })).toBeVisible();
  const region = page.getByRole('status').filter({ hasText: status });
  await expect(region).toBeVisible({ timeout: 10_000 });
  await expect(page.getByRole('main').getByRole('listitem')).toHaveCount(0);
  subject(page).region ??= (await region.elementHandle())!;
});

Then('the status changed in place', async ({ page }) => {
  // A live region announces only while it stays on the page; after a reload the first one is gone.
  const current = await page.getByRole('status').filter({ hasText: 'Starting the environment' }).elementHandle();
  expect(await subject(page).region!.evaluate((first, now) => first === now, current)).toBe(true);
});

Then('the signpost moves', async ({ page }) => {
  const running = await page.getByRole('status').evaluate((region) =>
    region.getAnimations({ subtree: true }).filter((a) => a.playState === 'running').length);
  expect(running).toBeGreaterThan(0);
});

Given('I prefer reduced motion', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
});

Then('nothing on the page moves', async ({ page }) => {
  const running = await page.evaluate(() => document.getAnimations().filter((a) => a.playState === 'running').length);
  expect(running).toBe(0);
  // The logo's steam is an animation inside the SVG file, so only its source tells.
  const logo = page.getByRole('img', { name: 'bakers.build' });
  expect(await logo.evaluate((img: HTMLImageElement) => img.currentSrc)).not.toContain('steam');
});

Then('the link page is titled {string}', async ({ page }, title: string) => {
  await expect(page.getByRole('heading', { level: 1, name: title, exact: true })).toBeVisible({ timeout: 10_000 });
});

Then('the link page shows {string}', async ({ page }, text: string) => {
  await expect(page.getByText(text)).toBeVisible();
});

Then('the link entry point is denied', async ({ page }) => {
  // A workspace a person is not in answers 404, never 403 (no existence leak).
  expect([403, 404]).toContain(subject(page).response?.status());
});

Then(/^(\d+) link messages? (?:was|were) sent$/, async ({ page }, count: number) => {
  const sent = php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${subject(page).ticket}");`,
    'print \\Drupal::entityTypeManager()->getStorage("bb_inbox_message")->getQuery()->accessCheck(FALSE)->condition("ticket_id", $t->id())->count()->execute();',
  ].join(' ')).split('\n').pop();
  expect(Number(sent)).toBe(count);
});
