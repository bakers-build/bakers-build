// The ticket's Addons card, inline below Reviews, beside the Testing tab's
// instruction and again in the More menu's Addons dialog: a reviewer sends the Ports
// addon's single `tunnel` message, a simulated conductor answers the inbox
// message, and the card shows the Markdown result — only to the requester who
// sent it. The conductor and its addon are drush fixtures on a disposable
// ticket, so no seeded fixture changes and the feature stays re-runnable.
import { Given, When, Then } from '../../bdd.fixtures';
import { createBdd } from 'playwright-bdd';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';
import { test } from '../../bdd.fixtures';
import { php } from '../../support/drush';
import { safe } from '../../support/listing';

const { After } = createBdd(test);

/** The addon version this feature registers; never a real ports release. */
const VERSION = '0.0.0-e2e';

const PORTS_DEFINITION = {
  name: 'ports',
  version: VERSION,
  contract: 2,
  label: 'Test services',
  messages: {
    tunnel: { label: 'Share services', access: 'view' },
  },
  // As `bakers-cli/addons/ports/src/preset.ts`: the Testing tab only.
  slots: [{ slot: 'TICKET_TESTING_SIDEBAR' }],
};

/** An addon that declares no extension point: it shows only in the Addons dialog. */
const LOOSE_DEFINITION = {
  name: 'loose',
  version: VERSION,
  contract: 2,
  label: 'Loose',
  messages: {
    ping: { label: 'Ping loose', access: 'view' },
  },
};

/** The synthetic `links` addon the conductor registers: one message per link key,
 * no extension point, so it shows only in the Addons dialog. */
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
          user: {
            type: 'string',
            enum: ['north-lead', 'north-guest'],
            enumLabels: { 'north-lead': 'Lead in team North', 'north-guest': 'Guest in team North' },
          },
        },
      },
    },
  },
};

/** The synthetic `test_accounts` addon: one `test_as` message choosing a test account. */
const TEST_ACCOUNTS_DEFINITION = {
  name: 'test_accounts',
  version: VERSION,
  contract: 2,
  label: 'Test as',
  messages: {
    test_as: {
      label: 'Test as',
      access: 'update',
      input: {
        type: 'object',
        required: ['account'],
        properties: {
          account: {
            type: 'string',
            enum: ['north-lead', 'north-guest'],
            enumLabels: { 'north-lead': 'Northside lead', 'north-guest': 'Northside guest' },
          },
        },
      },
    },
  },
};

const DEFINITIONS: Record<string, typeof PORTS_DEFINITION | typeof LINKS_DEFINITION | typeof LOOSE_DEFINITION | typeof TEST_ACCOUNTS_DEFINITION> = {
  ports: PORTS_DEFINITION,
  links: LINKS_DEFINITION,
  loose: LOOSE_DEFINITION,
  test_accounts: TEST_ACCOUNTS_DEFINITION,
};

const disposable = new WeakMap<Page, { ticket: string; url: string; conductor?: string }>();

function subject(page: Page) {
  const found = disposable.get(page);
  if (!found) throw new Error('No disposable addons ticket was created in this scenario.');
  return found;
}

/** A PHP string literal holding JSON; the JSON carries no double quote escaping issue for drush. */
function jsonLiteral(value: unknown): string {
  return `base64_decode("${Buffer.from(JSON.stringify(value)).toString('base64')}")`;
}

async function createTicket(page: Page, definition?: (typeof DEFINITIONS)[string]): Promise<void> {
  const withConductor = !!definition;
  const title = `Addons ${withConductor ? 'with' : 'without'} conductor ${Date.now()}`;
  const output = php([
    '$etm = \\Drupal::entityTypeManager();',
    '$p = current($etm->getStorage("bb_project")->loadByProperties(["key" => "BB"]));',
    'if (!$p) { print "NO_PROJECT"; return; }',
    `$t = $etm->getStorage("bb_ticket")->create(["project_id" => $p->id(), "title" => "${title}", "workflow" => "bb_work", "state" => "working"]);`,
    '$c = NULL;',
    withConductor
      ? '$c = current($etm->getStorage("bb_conductor")->loadByProperties(["project_id" => $p->id()])); if (!$c) { print "NO_CONDUCTOR"; return; } $t->set("conductor_id", $c->id());'
      : '',
    '$t->save();',
    withConductor
      ? [
          '$ws = NULL;',
          '$proj = $etm->getStorage("bb_project")->load($c->get("project_id")->target_id);',
          '$group = $proj?->getGroup(); $ws = $group?->getWorkspace();',
          'if (!$ws) { print "NO_WORKSPACE"; return; }',
          `$def = ${jsonLiteral(definition)};`,
          // A definition is immutable and keyed by its fingerprint, so a changed
          // one (slots added) is a new row; the conductor leaves the older rows.
          `$s = $etm->getStorage("bb_addon"); $a = NULL; foreach ($s->loadByProperties(["workspace_id" => $ws->id(), "name" => "${definition?.name}", "version" => "${VERSION}"]) as $o) { if ($o->get("fingerprint")->value === \\Drupal\\bb_addon\\Entity\\BbAddon::fingerprintOf($def)) { $a = $o; } elseif ($o->runsOn($c)) { $o->removeConductor($c)->save(); } }`,
          'if (!$a) { $a = $s->create(["workspace_id" => $ws->id(), "name" => "' + definition?.name + '", "version" => "' + VERSION + '", "contract" => 2, "definition" => $def]); }',
          // Another feature's worker may store the same row first (unique key): use that one.
          'try { $a->addConductor($c)->save(); } catch (\\Exception $e) { $a = current($s->loadByProperties(["workspace_id" => $ws->id(), "name" => "' + definition?.name + '", "version" => "' + VERSION + '", "fingerprint" => \\Drupal\\bb_addon\\Entity\\BbAddon::fingerprintOf($def)])); $a->addConductor($c)->save(); }',
        ].join(' ')
      : '',
    'print $t->uuid() . "|" . $t->toUrl()->toString() . "|" . ($c ? $c->id() : "");',
  ].join(' '));
  if (!output.includes('|')) throw new Error(`The disposable addons ticket did not settle: "${output}".`);
  const [ticket, url, conductor] = output.split('\n').pop()!.split('|');
  disposable.set(page, { ticket, url, conductor: conductor || undefined });
}

/** Answers the newest pending message of the ticket as the conductor would. */
function answer(page: Page, messageId: string, markdown: string): void {
  const { ticket } = subject(page);
  const out = php([
    '$etm = \\Drupal::entityTypeManager();',
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${ticket}");`,
    '$s = $etm->getStorage("bb_inbox_message");',
    `$ids = $s->getQuery()->accessCheck(FALSE)->condition("ticket_id", $t->id())->condition("message_id", "${safe(messageId)}")->condition("status", "pending")->sort("id", "DESC")->range(0, 1)->execute();`,
    'if (!$ids) { print "NO_MESSAGE"; return; }',
    '$m = $s->load(reset($ids));',
    // PHP's "\n" carries a multi-line answer through the one-line drush snippet.
    `$m->setResult("done", ["markdown" => "${safe(markdown).replace(/\n/g, '\\n')}"]);`,
    '$v = $m->validate(); if (count($v)) { print "INVALID " . $v[0]->getMessage(); return; }',
    '$m->save(); print "OK";',
  ].join(' '));
  if (!out.endsWith('OK')) throw new Error(`The conductor could not answer ${messageId}: "${out}".`);
}

After({ tags: '@feature:ticket-addons or @feature:ticket-testing' }, async ({ page }) => {
  const uuid = disposable.get(page)?.ticket;
  disposable.delete(page);
  if (!uuid) return;
  php([
    '$etm = \\Drupal::entityTypeManager();',
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${uuid}");`,
    'if (!$t) { return; }',
    'foreach (["bb_inbox_message"] as $type) { $s = $etm->getStorage($type); $s->delete($s->loadByProperties(["ticket_id" => $t->id()])); }',
    '$t->delete();',
  ].join(' '));
});

Given('a disposable addons ticket without conductor', async ({ page }) => {
  await createTicket(page);
});

Given('a disposable addons ticket whose conductor runs the {word} addon', async ({ page }, name: string) => {
  if (!DEFINITIONS[name]) throw new Error(`No addon definition "${name}".`);
  await createTicket(page, DEFINITIONS[name]);
});

/** The card copy a page's steps act on; the Overview copy when unset. */
const copyOf = new WeakMap<Page, 'dialog' | 'testing'>();

// Each copy carries its own id, so a locator never matches two.
const card = (page: Page) => {
  const copy = copyOf.get(page);
  return page.locator(copy ? `#bakers-addons-card-${copy}` : '#bakers-addons-card');
};

/** The shared conductor can run other addons (the overview probe), whose tab
 * may come first; every assertion here is about Test services (ports). */
async function showPorts(page: Page): Promise<void> {
  const ports = card(page).getByRole('link', { name: 'Test services', exact: true });
  if ((await ports.count()) > 0) {
    await ports.click();
    await expect(card(page).getByRole('link', { name: 'Share services', exact: true })).toBeVisible();
  }
}

Given('{string} reviews the disposable addons ticket', async ({ page }, account: string) => {
  const { ticket } = subject(page);
  const out = php([
    `$u = current(\\Drupal::entityTypeManager()->getStorage("user")->loadByProperties(["name" => "${safe(account)}"]));`,
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${ticket}");`,
    'if (!$u || !$t) { print "NONE"; return; } $t->set("reviewers", [$u->id()])->save(); print "OK";',
  ].join(' '));
  if (!out.endsWith('OK')) throw new Error(`${account} could not become the reviewer: "${out}".`);
});

// The Testing tab opens only on a ready-to-test ticket; no instruction needed.
Given('the disposable addons ticket is ready to test', async ({ page }) => {
  const out = php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${subject(page).ticket}");`,
    'if (\\Drupal::service(\\Drupal\\bb_core\\Ticket\\ReadyToTestLabel::class)->add($t)) { $t->save(); }',
    'print \\Drupal\\bb_core\\Ticket\\ReadyToTestLabel::has($t) ? "OK" : "NO";',
  ].join(' '));
  if (!out.endsWith('OK')) throw new Error(`The disposable addons ticket did not become ready to test: "${out}".`);
});

Given('the disposable addons ticket links {string} titled {string}', async ({ page }, url: string, title: string) => {
  const out = php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${subject(page).ticket}");`,
    `$t->get("links")->appendItem(["uri" => "${safe(url)}", "title" => "${safe(title)}"]); $t->save(); print "OK";`,
  ].join(' '));
  if (!out.endsWith('OK')) throw new Error(`The disposable addons ticket did not get the link: "${out}".`);
});

Then("the disposable addons ticket's Testing tab is refused", async ({ page }) => {
  const response = await page.goto(`${subject(page).url}/testing`);
  expect(response?.status()).toBe(403);
});

When('I visit the disposable addons ticket', async ({ page }) => {
  copyOf.delete(page);
  await page.goto(subject(page).url);
  if ((await card(page).count()) > 0) await showPorts(page);
});

When("I visit the disposable addons ticket's Testing tab", async ({ page }) => {
  copyOf.set(page, 'testing');
  await page.goto(`${subject(page).url}/testing`);
  if ((await card(page).count()) > 0) await showPorts(page);
});

Then('the page offers neither the {string} addon nor {string}', async ({ page }, addon: string, message: string) => {
  await expect(page.getByRole('link', { name: addon, exact: true })).toHaveCount(0);
  await expect(page.getByRole('link', { name: message, exact: true })).toHaveCount(0);
});

Then('the addons card sits directly below the Reviews block', async ({ page }) => {
  // Inspector rows are siblings; the row before the card is the Reviews zone.
  const above = card(page).locator('xpath=preceding-sibling::*[1]');
  await expect(above.locator('[data-zone-heading]').first()).toHaveText('Reviews');
});

When("I open the ticket's Addons", async ({ page }) => {
  // Addons sits in the page header's More menu, a native details element.
  const menu = page.locator('[data-page-header] [data-action-menu]');
  await menu.locator('summary').click();
  await menu.getByRole('menuitem', { name: 'Addons', exact: true }).click();
  copyOf.set(page, 'dialog');
  // With JavaScript the card opens in the overlay, as the menu's other items.
  await expect(page.locator('#bakers-overlay dialog #bakers-addons-card-dialog')).toBeVisible();
  await showPorts(page);
});

/** The labels of the add-ons the current card copy shows, as the server picks them. */
function cardMembers(page: Page): string[] {
  const { ticket } = subject(page);
  const copy = copyOf.get(page);
  const placement = copy === 'dialog' ? 'dialog' : copy === 'testing' ? 'TICKET_TESTING_SIDEBAR' : 'TICKET_OVERVIEW_SIDEBAR';
  const out = php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${ticket}");`,
    '$a = \\Drupal::service("bb_addon.repository")->forTicket($t);',
    `if ("${placement}" !== "dialog") { $a = \\Drupal\\bb_addon\\AddonSlots::inSlot($a, "${placement}"); }`,
    'print json_encode(array_values(array_map(fn ($x) => $x->label(), $a)));',
  ].join(' '));
  return JSON.parse(out.split('\n').pop()!);
}

/** Shows the named add-on in the card; fails when the card does not hold it. */
async function openAddon(page: Page, name: string): Promise<void> {
  const tab = card(page).getByRole('link', { name, exact: true });
  if ((await tab.count()) === 0) {
    // No such tab: only a card of exactly this one add-on (no tab row) passes.
    expect(cardMembers(page)).toEqual([name]);
    await expect(card(page)).toBeVisible();
    return;
  }
  await tab.click();
  // The card is swapped whole; the new panel marks its tab as the current one.
  await expect(card(page).getByRole('link', { name, exact: true })).toHaveAttribute('aria-current', 'page');
}

When('I open the {string} tab of the addons card', async ({ page }, name: string) => {
  await openAddon(page, name);
});

Then('the addons card has no {string} field and no {string} button', async ({ page }, field: string, name: string) => {
  await expect(card(page).getByRole('combobox', { name: field, exact: true })).toHaveCount(0);
  await expect(card(page).getByRole('button', { name, exact: true })).toHaveCount(0);
});

Then('the addons card offers the {string} choices {string} and {string}', async ({ page }, field: string, a: string, b: string) => {
  const select = card(page).getByRole('combobox', { name: field, exact: true });
  await expect(select.getByRole('option', { name: a, exact: true })).toHaveCount(1);
  await expect(select.getByRole('option', { name: b, exact: true })).toHaveCount(1);
});

When('I choose {string} as the {string} and press {string} in the addons card', async ({ page }, option: string, field: string, button: string) => {
  await card(page).getByRole('combobox', { name: field, exact: true }).selectOption({ label: option });
  await card(page).getByRole('button', { name: button, exact: true }).click();
});

Then('I do not see the addons card', async ({ page }) => {
  await expect(card(page)).toHaveCount(0);
});

Then('the addons card offers {string}', async ({ page }, name: string) => {
  await expect(card(page).getByRole('link', { name, exact: true })).toBeVisible();
});

When('I click {string} in the addons card', async ({ page }, name: string) => {
  await card(page).getByRole('link', { name, exact: true }).click();
});

/** The payload of the newest pending message of that id, or NONE. */
function pendingExists(page: Page, messageId: string): string | undefined {
  const { ticket } = subject(page);
  return php([
    `$t = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_ticket", "${ticket}");`,
    `$ids = \\Drupal::entityTypeManager()->getStorage("bb_inbox_message")->getQuery()->accessCheck(FALSE)->condition("ticket_id", $t->id())->condition("message_id", "${safe(messageId)}")->condition("status", "pending")->execute();`,
    'print $ids ? "YES" : "NONE";',
  ].join(' ')).split('\n').pop();
}

Then('a pending {string} message exists', async ({ page }, messageId: string) => {
  await expect.poll(() => pendingExists(page, messageId)).toBe('YES');
});

When('the conductor answers {string} with the link {string} labelled {string}', async ({ page }, messageId: string, url: string, label: string) => {
  answer(page, messageId, `[${label}](${url})`);
});

When('the conductor answers {string} with {string}', async ({ page }, messageId: string, markdown: string) => {
  answer(page, messageId, markdown);
});

When('the conductor answers {string} with:', async ({ page }, messageId: string, markdown: string) => {
  answer(page, messageId, markdown);
});

When('the conductor answers it with the shared URL {string}', async ({ page }, url: string) => {
  answer(page, 'ports.tunnel', `- [${url}](${url})`);
});

Then('the addons card shows the link {string}', async ({ page }, url: string) => {
  // The card polls every 3 s while the message is open; the answer lands on the next poll.
  await expect(card(page).locator(`a[href="${url}"]`).first()).toBeVisible({ timeout: 10_000 });
});

Then('I do not see the link {string}', async ({ page }, url: string) => {
  await expect(page.locator(`a[href="${url}"]`)).toHaveCount(0);
});

Then('the addons card shows {string}', async ({ page }, text: string) => {
  await expect(card(page)).toContainText(text);
});

Then('I cannot open the disposable addons ticket', async ({ page }) => {
  const response = await page.goto(subject(page).url);
  expect([403, 404]).toContain(response?.status());
  await expect(card(page)).toHaveCount(0);
});

Then('the addons card offers {string} from the {string} addon', async ({ page }, message: string, addon: string) => {
  await openAddon(page, addon);
  await expect(card(page).getByRole('link', { name: message, exact: true })).toBeVisible();
});
