// The ticket's link entry point: a disposable runner (a copy of the BB
// project's seeded runner, so the same owner serves it) runs the `links`
// addon; the scenario answers its inbox message the way a real runner does in
// its next tick, while the entry point waits for that answer.
import { Given, When, Then } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { expect } from '@playwright/test';
import type { Page, Response } from '@playwright/test';
import { test } from '../../bdd.fixtures';
import { php } from '../../support/drush';

const { After } = createBdd(test);

/** The addon version this feature registers; never a real conductor release. */
const VERSION = '0.0.0-e2e';

const LINKS_DEFINITION = {
  name: 'links',
  version: VERSION,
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
};

type Subject = { ticket: string; url: string; conductor: string; response?: Response | null; target?: string };

const disposable = new WeakMap<Page, Subject>();

function subject(page: Page): Subject {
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
  const conductor = `e2e-links-${Date.now()}`;
  disposable.set(page, { ticket: '', url: '', conductor });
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
    `$s = $etm->getStorage("bb_addon"); $a = current($s->loadByProperties(["workspace_id" => $ws->id(), "name" => "links", "version" => "${VERSION}"]));`,
    `if (!$a) { $a = $s->create(["workspace_id" => $ws->id(), "name" => "links", "version" => "${VERSION}", "contract" => 2, "definition" => ${jsonLiteral(LINKS_DEFINITION)}]); }`,
    '$a->addConductor($c)->save();',
    'print $t->uuid() . "|" . $t->toUrl()->toString();',
  ].join(' '));
  if (!output.includes('|')) throw new Error(`The disposable link ticket did not settle: "${output}".`);
  const [ticket, url] = output.split('\n').pop()!.split('|');
  disposable.set(page, { ticket, url, conductor });
}

/** The newest pending `links.login` message of the ticket, or NONE. */
function pendingLogin(page: Page): string {
  return php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${subject(page).ticket}");`,
    '$ids = \\Drupal::entityTypeManager()->getStorage("bb_inbox_message")->getQuery()->accessCheck(FALSE)->condition("ticket_id", $t->id())->condition("message_id", "links.login")->condition("status", "pending")->sort("id", "DESC")->range(0, 1)->execute();',
    'print $ids ? reset($ids) : "NONE";',
  ].join(' ')).split('\n').pop()!;
}

/** Answers the message as the runner would: done, with the link as Markdown. */
function answer(id: string, markdown: string): void {
  const out = php([
    `$m = \\Drupal::entityTypeManager()->getStorage("bb_inbox_message")->load(${Number(id)});`,
    `$m->setResult("done", ["markdown" => ${jsonLiteral(markdown)}]);`,
    '$v = $m->validate(); if (count($v)) { print "INVALID " . $v[0]->getMessage(); return; }',
    '$m->save(); print "OK";',
  ].join(' '));
  if (!out.endsWith('OK')) throw new Error(`The runner could not answer links.login: "${out}".`);
}

After({ tags: '@feature:ticket-link-entry' }, async ({ page }) => {
  const found = disposable.get(page);
  disposable.delete(page);
  if (!found) return;
  php([
    '$etm = \\Drupal::entityTypeManager();',
    `$c = current($etm->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "${found.conductor}"]));`,
    'if ($c) { foreach ($etm->getStorage("bb_ticket")->loadByProperties(["conductor_id" => $c->id()]) as $t) { $s = $etm->getStorage("bb_inbox_message"); $s->delete($s->loadByProperties(["ticket_id" => $t->id()])); $t->delete(); } }',
    `foreach ($etm->getStorage("bb_addon")->loadByProperties(["name" => "links", "version" => "${VERSION}"]) as $a) { $a->delete(); }`,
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

When(
  "I open the ticket's login link for {string} and the runner answers",
  async ({ page, baseURL }, user: string) => {
    // The ticket page itself, so the redirect lands somewhere the browser can load.
    const target = new URL(`${subject(page).url}?link-opened=1`, baseURL).toString();
    subject(page).target = target;
    // The entry point holds the request until the runner answers.
    const opened = page.goto(entryUrl(page, user));
    await expect.poll(() => pendingLogin(page), { timeout: 15_000 }).not.toBe('NONE');
    answer(pendingLogin(page), `[Log in to the preview](${target})\n_local only — no tunnel runs_`);
    subject(page).response = await opened;
  },
);

Then('I land on the link the runner answered with', async ({ page }) => {
  await expect(page).toHaveURL(subject(page).target!);
});

Then('the link entry point shows {string}', async ({ page }, text: string) => {
  await expect(page.getByText(text)).toBeVisible();
});

Then('the link entry point is denied', async ({ page }) => {
  // A workspace a person is not in answers 404, never 403 (no existence leak).
  expect([403, 404]).toContain(subject(page).response?.status());
});

Then('no link message was sent', async ({ page }) => {
  expect(pendingLogin(page)).toBe('NONE');
});
