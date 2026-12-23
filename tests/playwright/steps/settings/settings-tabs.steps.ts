// The browser proof that a Settings tab is the entity's own edit form and
// saves only on an explicit Save. Nothing on the PHP side can show that a blur
// does NOT reach storage, or that a native Save round trip does, so this
// drives real edits through a real browser and reads storage through Drush.
//
// Every scenario builds its own disposable workspace, group, team and project,
// owned by a throwaway account and led by the recipe's `user.lead`. Renaming
// a seeded fixture instead would race the concurrent features that assert
// `workspace.home`'s name text. Routes are resolved by route name from the
// created entities' own route parameters (workspace slug, project key), never
// hardcoded.
import { randomUUID } from 'node:crypto';
import { createBdd } from 'playwright-bdd';
import { Drush } from '../../support/drush';
import { join } from 'node:path';
import type { Locator, Page, Request } from '@playwright/test';
import { test, expect } from '../../bdd.fixtures';
import { commandText } from '../../support/command-text';
import { openDialog, openInDialog } from '../../support/dialog';
import { RAIL_ISLAND } from '../../support/shell';

const { Given, When, Then, After } = createBdd(test);

type Surface = 'workspace' | 'project' | 'group' | 'team';

interface SettingsWorld {
  uid: string;
  slug: string;
  projectPage: string;
  ids: Record<Surface, string>;
  urls: Record<Surface, string>;
  names: Record<Surface, string>;
}

let world: SettingsWorld | undefined;
let current: Surface = 'project';
let strangerStatus: number | undefined;
let guestSlug: string | undefined;
let invitation = '';
const vpnSecrets: string[] = [];

function php(code: string): string {
  return Drush.exec(`php:eval '${code}'`).trim();
}

function storedField(surface: Surface, field: string): string {
  if (!world) throw new Error('No disposable Settings world was built.');
  return php(
    `\\Drupal::entityTypeManager()->getStorage("bb_${surface}")->resetCache(); ` +
      `print \\Drupal::entityTypeManager()->getStorage("bb_${surface}")->load(${world.ids[surface]})->get("${field}")->value;`,
  );
}

function removeWorld(slug: string): void {
  php(
    [
      '$etm = \\Drupal::entityTypeManager();',
      `$w = current($etm->getStorage("bb_workspace")->loadByProperties(["slug" => "${slug}"]));`,
      'if ($w) {',
      'foreach ($etm->getStorage("bb_group")->loadByProperties(["workspace_id" => $w->id()]) as $g) {',
      'foreach ($etm->getStorage("bb_project")->loadByProperties(["group_id" => $g->id()]) as $p) { $p->delete(); }',
      '$g->delete(); }',
      'foreach ($etm->getStorage("bb_team")->loadByProperties(["workspace_id" => $w->id()]) as $t) { $t->delete(); }',
      '$owner = $w->get("owner_user_id")->target_id;',
      '$w->delete();',
      'if ($owner) { $etm->getStorage("user")->load($owner)?->delete(); } }',
    ].join(' '),
  );
}

After({ tags: '@feature:settings-tabs' }, async () => {
  vpnSecrets.length = 0;
  if (guestSlug) removeWorld(guestSlug);
  guestSlug = undefined;
  if (!world) return;
  const { slug } = world;
  world = undefined;
  removeWorld(slug);
});

function nameField(page: Page) {
  return page.getByLabel('Name', { exact: true });
}

function saveButton(page: Page) {
  return page.getByRole('button', { name: 'Save', exact: true });
}

/** Clicks Save and waits for the native document round trip to land. */
async function save(page: Page): Promise<void> {
  await Promise.all([page.waitForEvent('load'), saveButton(page).click()]);
}

// Shared with `workspace-invite.feature`: the recipe's `user.lead`, resolved
// by fixture uuid rather than a hardcoded uid.
Given('I am signed in as a workspace lead', async ({ page, authProvider, apiClient }) => {
  const uuid = apiClient.fixtureId('user.lead');
  const uid = Number(
    php(`$a = \\Drupal::service("entity.repository")->loadEntityByUuid("user", "${uuid}"); if (!$a) { throw new \\RuntimeException("Missing account fixture"); } print $a->id();`),
  );
  expect(uid, 'no account fixture user.lead').toBeGreaterThan(0);
  await authProvider.login(page, String(uid));
});

Given('I lead a disposable workspace world', async ({ page, authProvider, apiClient }) => {
  const suffix = randomUUID().slice(0, 8);
  const slug = `settings-${suffix}`;
  const lead = apiClient.fixtureId('user.lead');
  const out = php(
    [
      '$etm = \\Drupal::entityTypeManager();',
      `$lead = $etm->getStorage("user")->loadByProperties(["uuid" => "${lead}"]); $lead = reset($lead);`,
      `$owner = $etm->getStorage("user")->create(["name" => "${slug}-owner", "status" => 1]); $owner->save();`,
      `$w = $etm->getStorage("bb_workspace")->create(["name" => "Settings ${suffix}", "slug" => "${slug}", "owner_user_id" => $owner->id()]); $w->save();`,
      `$g = $etm->getStorage("bb_group")->create(["name" => "Settings group ${suffix}", "workspace_id" => $w->id(), "owner_user_id" => $owner->id()]); $g->save();`,
      `$t = $etm->getStorage("bb_team")->create(["name" => "Settings team ${suffix}", "workspace_id" => $w->id(), "owner_user_id" => $owner->id()]); $t->save();`,
      `$p = $etm->getStorage("bb_project")->create(["name" => "Settings project ${suffix}", "key" => "S${suffix.toUpperCase().replace(/[^A-Z]/g, 'X').slice(0, 5)}", "group_id" => $g->id(), "teams" => [$t->id()], "owner_user_id" => $owner->id()]); $p->save();`,
      '\\Drupal\\og\\Og::createMembership($w, $lead)->setRoles([$etm->getStorage("og_role")->load("bb_workspace-bb_workspace-lead")])->save();',
      '\\Drupal\\og\\Og::createMembership($t, $lead)->setRoles([$etm->getStorage("og_role")->load("bb_team-bb_team-lead")])->save();',
      '\\Drupal::service("cache.static")->deleteAll();',
      'print json_encode([',
      '"uid" => $lead->id(),',
      '"ids" => ["workspace" => $w->id(), "project" => $p->id(), "group" => $g->id(), "team" => $t->id()],',
      '"projectPage" => $p->toUrl()->toString(),',
      '"names" => ["workspace" => $w->label(), "project" => $p->label(), "group" => $g->label(), "team" => $t->label()],',
      '"urls" => [',
      '"workspace" => \\Drupal\\Core\\Url::fromRoute("bb_core.bb_workspace.settings", ["bb_workspace" => $w->getSlug()])->toString(),',
      '"project" => \\Drupal\\Core\\Url::fromRoute("bb_core.bb_project.settings", $p->toUrl()->getRouteParameters())->toString(),',
      '"group" => \\Drupal\\Core\\Url::fromRoute("bb_core.bb_group.settings", $g->toUrl()->getRouteParameters())->toString(),',
      '"team" => \\Drupal\\Core\\Url::fromRoute("bb_core.bb_team.settings", $t->toUrl()->getRouteParameters())->toString(),',
      ']]);',
    ].join(' '),
  );
  const built = JSON.parse(out) as Omit<SettingsWorld, 'slug' | 'uid'> & { uid: string };
  world = { slug, uid: String(built.uid), projectPage: built.projectPage, ids: built.ids, urls: built.urls, names: built.names };
  await authProvider.login(page, String(built.uid));
});

When('I open the {word} Settings', async ({ page }, surface: Surface) => {
  if (!world) throw new Error('No disposable Settings world was built.');
  current = surface;
  const response = await page.goto(world.urls[surface]);
  expect(response?.status()).toBe(200);
  await expect(nameField(page)).toHaveValue(world.names[surface]);
});

When('I open the project page', async ({ page }) => {
  if (!world) throw new Error('No disposable Settings world was built.');
  current = 'project';
  const response = await page.goto(world.projectPage);
  expect(response?.status()).toBe(200);
});

// A tab click is an htmx GET, and core's `htmx-assets.js` puts
// `ajax_page_state[...]` on its query. Carried into the native Save, it tells
// Drupal every library is already loaded: the landing page has no CSS or JS.
Then('the page loaded its own assets without htmx transport keys', async ({ page }) => {
  expect(page.url()).not.toContain('ajax_page_state');
  expect(await page.locator('link[rel="stylesheet"]').count()).toBeGreaterThan(0);
  expect(await page.locator('script[src]').count()).toBeGreaterThan(0);
});

// No entity write may follow an edit: the old autosave POSTed on change
// (debounced 100 ms), so blur, dispatch change and observe a bounded window
// in which no POST leaves the page. Lookup GETs are allowed.
When('I set the name to {string} and leave the field', async ({ page }, value: string) => {
  const posts: string[] = [];
  const onRequest = (request: Request) => {
    if (request.method() === 'POST') posts.push(request.url());
  };
  page.on('request', onRequest);
  await nameField(page).fill(value);
  await nameField(page).blur();
  await nameField(page).dispatchEvent('change');
  // Five times the old debounce: long enough for any autosave POST to leave.
  await page.waitForTimeout(500);
  page.off('request', onRequest);
  expect(posts, 'an edit sent a POST before Save').toEqual([]);
});

When('I set the name to {string} and save the Settings', async ({ page }, value: string) => {
  await nameField(page).fill(value);
  await save(page);
});

When('I save the Settings', async ({ page }) => {
  await save(page);
});

Then('the {word} name is still stored unchanged', async ({}, surface: Surface) => {
  expect(storedField(surface, 'name')).toBe(world!.names[surface]);
});

Then('the {word} name is stored as {string}', async ({}, surface: Surface, value: string) => {
  expect(storedField(surface, 'name')).toBe(value);
});

Then('Save is visible and reachable by keyboard', async ({ page }) => {
  await expect(saveButton(page)).toBeVisible();
  await expect(saveButton(page)).toBeEnabled();
  await nameField(page).focus();
  for (let i = 0; i < 20; i++) {
    await page.keyboard.press('Tab');
    if (await saveButton(page).evaluate((el) => el === document.activeElement)) return;
  }
  throw new Error('Save was not reached by Tab from the name field.');
});

// Settings and the ticket properties share one save pattern: Save sits in a
// right-aligned action row that follows every field (a Settings row may add a
// secondary link after Save). Measured on the rendered boxes, not on classes.
Then('the form Save sits at the right of the action row below its fields', async ({ page }) => {
  const save = page.getByRole('button', { name: 'Save', exact: true });
  await expect(save).toHaveCount(1);
  const form = page.locator('form').filter({ has: save });
  const geometry = await form.evaluate((element) => {
    const button = Array.from(element.querySelectorAll('button, input[type="submit"]'))
      .find((control) => (control.textContent || (control as HTMLInputElement).value || '').trim() === 'Save')!;
    const actions = button.parentElement!;
    const row = actions.getBoundingClientRect();
    const fields = Array.from(element.querySelectorAll('input:not([type="hidden"]):not([type="submit"]), select, textarea, [data-option-picker-trigger]'))
      .filter((control) => !actions.contains(control))
      .map((control) => control.getBoundingClientRect())
      .filter((box) => box.width > 0 && box.height > 0);
    const controls = Array.from(actions.children).map((child) => child.getBoundingClientRect()).filter((box) => box.width > 0);
    return {
      lastRight: Math.max(...controls.map((box) => box.right)),
      rowRight: row.right,
      rowTop: row.top,
      lowestField: Math.max(...fields.map((box) => box.bottom)),
    };
  });
  expect(geometry.rowRight - geometry.lastRight).toBeLessThanOrEqual(1);
  expect(geometry.rowTop).toBeGreaterThanOrEqual(geometry.lowestField);
});

// A status message is a toast: announced as a status, fixed at the viewport's
// bottom-right corner, and hidden again after a few seconds.
Then('the saved confirmation is a toast that hides again', async ({ page }) => {
  const toast = page.locator('#messages-status');
  await expect(toast).toBeVisible();
  await expect(toast).toHaveAttribute('role', 'status');
  await expect(toast).toHaveText(/ saved\.$/);
  const box = (await toast.boundingBox())!;
  const viewport = page.viewportSize()!;
  expect(viewport.width - (box.x + box.width)).toBeLessThan(48);
  expect(viewport.height - (box.y + box.height)).toBeLessThan(48);
  await expect(toast).toBeHidden({ timeout: 8000 });
});

Then('I am on the {word} Settings with a saved message', async ({ page }, surface: Surface) => {
  expect(new URL(page.url()).pathname).toBe(world!.urls[surface]);
  await expect(page.getByText(/ saved\.\s*$/).first()).toBeVisible();
  await expect(saveButton(page)).toBeVisible();
});

Then('the workspace slug is unchanged', async () => {
  expect(storedField('workspace', 'slug')).toBe(world!.slug);
});

// The test stacks keep FEATURE_FLAG_RUN_LOG_STORAGE off, as SaaS does.
Then('run-log storage is shown as unavailable without a checkbox', async ({ page }) => {
  await expect(page.getByText('Unavailable: this deployment does not store agent transcripts.')).toBeVisible();
  await expect(page.getByRole('checkbox', { name: 'Store agent run logs' })).toHaveCount(0);
});

Then('the workspace run-log opt-in is stored as off', async () => {
  expect(['', '0']).toContain(storedField('workspace', 'run_log_storage_enabled'));
});

// `novalidate` skips the browser's `required` check so the request reaches
// Form API: the server must reject it, not the client.
When('I submit the name empty past browser validation', async ({ page }) => {
  await nameField(page).fill('');
  await page.locator('form[data-bakers-tab-body="settings"]').evaluate((form) => form.setAttribute('novalidate', ''));
  await save(page);
});

Then('the name is reported as required', async ({ page }) => {
  await expect(page.getByText(/Name field is required/).first()).toBeVisible();
  await expect(nameField(page)).toHaveValue('');
  expect(new URL(page.url()).pathname).toBe(world!.urls[current]);
});

Then('the name field shows the stored project name', async ({ page }) => {
  await expect(nameField(page)).toHaveValue(world!.names.project);
  expect(storedField('project', 'name')).toBe(world!.names.project);
});

When('I set the name to {string} and submit with a tampered form token', async ({ page }, value: string) => {
  await nameField(page).fill(value);
  await page.locator('form[data-bakers-tab-body="settings"] input[name="form_token"]').evaluate((input) => {
    (input as HTMLInputElement).value = 'forged';
  });
  await save(page);
});

When('a stranger requests the project Settings', async ({ page, authProvider, apiClient }) => {
  const uuid = apiClient.fixtureId('user.stranger');
  const uid = php(`$a = \\Drupal::service("entity.repository")->loadEntityByUuid("user", "${uuid}"); print $a->id();`);
  await authProvider.login(page, uid);
  const response = await page.goto(world!.urls.project);
  strangerStatus = response?.status();
});

Then('the stranger is denied', async () => {
  expect(strangerStatus).toBe(403);
  expect(storedField('project', 'name')).toBe(world!.names.project);
});

Then('the rail links {string}', async ({ page }, name: string) => {
  await expect(page.locator(RAIL_ISLAND).getByRole('link', { name, exact: true })).toBeVisible();
});

// Any entity's Settings form, its fields named by label. Consumers:
// features/entity-detail, conductors, machines.
function settingsForm(page: Page) {
  return page.locator('form[data-bakers-tab-body="settings"]');
}

When('I set {string} to {string} on the Settings', async ({ page }, label: string, value: string) => {
  await settingsForm(page).getByLabel(label, { exact: true }).fill(value);
});

When('I choose {string} for {string} on the Settings', async ({ page }, values: string, label: string) => {
  await settingsForm(page).getByLabel(label, { exact: true }).selectOption(values.split(', '));
});

When('I tick {string} on the Settings', async ({ page }, label: string) => {
  await settingsForm(page).getByLabel(label, { exact: true }).check();
});

When('I untick {string} on the Settings', async ({ page }, label: string) => {
  await settingsForm(page).getByLabel(label, { exact: true }).uncheck();
});

Then('the Settings show {string} ticked', async ({ page }, label: string) => {
  await expect(settingsForm(page).getByLabel(label, { exact: true })).toBeChecked();
});

Then('the Settings show {string} unticked', async ({ page }, label: string) => {
  await expect(settingsForm(page).getByLabel(label, { exact: true })).not.toBeChecked();
});

Then('the Settings do not offer {string}', async ({ page }, label: string) => {
  await expect(settingsForm(page).getByLabel(label, { exact: true })).toHaveCount(0);
});

Then('the Settings offer {string}', async ({ page }, label: string) => {
  await expect(settingsForm(page).getByLabel(label, { exact: true })).toBeEditable({ timeout: 10000 });
});

Then('the Settings offer the action {string}', async ({ page }, name: string) => {
  await expect(settingsForm(page).getByRole('link', { name, exact: true })).toBeVisible();
});

// Team and favorite project images. The crop dialog's own steps (apply) come
// from avatar-crop.steps.ts; the image fixtures are the crop suite's.
function railMark(page: Page, name: string): Locator {
  return page.locator(RAIL_ISLAND).locator(`li:has(> div > a[aria-label="${name.replace(/"/g, '\\"')}"])`).locator('[data-person-mark]').first();
}

async function expectMark(mark: Locator, image: boolean): Promise<void> {
  await expect(mark).toHaveCount(1);
  if (image) {
    await expect(mark).toHaveJSProperty('tagName', 'IMG');
    // Loaded, not broken: the private avatar derivative answered for this reader.
    await expect.poll(() => mark.evaluate((img) => (img as HTMLImageElement).naturalWidth)).toBeGreaterThan(0);
  } else {
    await expect(mark).not.toHaveJSProperty('tagName', 'IMG');
  }
}

When('I choose the image {string} in the Settings', async ({ page }, file: string) => {
  await page.locator('input[type="file"][name^="files[image"]').setInputFiles(join(__dirname, '..', '..', 'fixtures', file));
  await expect(page.getByRole('dialog', { name: 'Crop image' })).toBeVisible();
});

When('I remove the image in the Settings', async ({ page }) => {
  await Promise.all([page.waitForEvent('load'), page.getByRole('button', { name: 'Remove', exact: true }).click()]);
  await save(page);
});

Then(/^the team page and its rail row show its (image|initials)$/, async ({ page }, shown: string) => {
  if (!world) throw new Error('No disposable Settings world was built.');
  const teamPage = php(`print \\Drupal::entityTypeManager()->getStorage("bb_team")->load(${world.ids.team})->toUrl()->toString();`);
  expect((await page.goto(teamPage))?.status()).toBe(200);
  await expectMark(page.locator('[data-page-header] [data-person-mark]').first(), shown === 'image');
  await expectMark(railMark(page, world.names.team), shown === 'image');
});

Given('the project is my favorite', async () => {
  if (!world) throw new Error('No disposable Settings world was built.');
  php(`\\Drupal::service(\\Drupal\\bb_core\\Profile\\Profiles::class)->forAccount(${world.uid}, ${world.ids.workspace})->toggleFavorite(${world.ids.project})->save();`);
});

Then(/^the rail row of the favorite project shows its (image|initials)$/, async ({ page }, shown: string) => {
  if (!world) throw new Error('No disposable Settings world was built.');
  expect((await page.goto(world.projectPage))?.status()).toBe(200);
  await expectMark(railMark(page, world.names.project), shown === 'image');
});

const VPN_CLIENT = 'VPN sign-in client';
let vpnPageStatus = 0;

async function openVpnClient(page: Page): Promise<Locator> {
  await openInDialog(page, page.getByRole('link', { name: VPN_CLIENT }));
  return openDialog(page);
}

Then('no VPN sign-in client is offered', async ({ page }) => {
  await expect(page.getByRole('link', { name: VPN_CLIENT })).toHaveCount(0);
});

When('I press {string} in the VPN sign-in client dialog', async ({ page }, button: string) => {
  const dialog = await openVpnClient(page);
  for (const secret of vpnSecrets) await expect(dialog).not.toContainText(secret);
  await dialog.getByRole('button', { name: button }).click();
});

Then('the VPN client ID and a new secret are shown', async ({ page }) => {
  await expect(openDialog(page)).toContainText('shown once');
  expect(await commandText(openDialog(page), 'Copy the client ID')).toMatch(/^headscale-[0-9a-f-]{36}$/);
  const secret = await commandText(openDialog(page), 'Copy the secret');
  expect(secret.length).toBeGreaterThan(30);
  expect(vpnSecrets).not.toContain(secret);
  vpnSecrets.push(secret);
});

When('I close the VPN sign-in client dialog', async ({ page }) => {
  await openDialog(page).getByRole('link', { name: 'Done' }).click();
  await expect(openDialog(page)).toHaveCount(0);
});

Then('the VPN sign-in client dialog offers {string}', async ({ page }, button: string) => {
  const dialog = await openVpnClient(page);
  await expect(dialog.getByRole('button', { name: button })).toBeVisible();
});

const VPN_PAGES = { 'VPN sign-in client': 'vpn-client', 'shared network': 'vpn-sharing' };

When(/^I request the (VPN sign-in client|shared network) page of "([^"]+)"$/, async ({ page }, name: keyof typeof VPN_PAGES, slug: string) => {
  vpnPageStatus = (await page.goto(`/${slug}/${VPN_PAGES[name]}`))?.status() ?? 0;
});

Then(/^the (?:VPN sign-in client|shared network) page answers (\d+)$/, async ({}, status: string) => {
  expect(vpnPageStatus).toBe(Number(status));
});

// Two workspaces on one private network. The disposable world owns it; a second
// workspace, led by another account, joins.
const SHARE = 'Share this network';
const JOIN = "Join another workspace's network";
const DETACH = 'Detach from this network';

async function openSharing(page: Page, name: string): Promise<Locator> {
  await openInDialog(page, settingsForm(page).getByRole('link', { name, exact: true }));
  return openDialog(page);
}

Given('my workspace has a service account', async () => {
  if (!world) throw new Error('No disposable Settings world was built.');
  php(`\\Drupal::entityTypeManager()->getStorage("user")->create(["name" => "${world.slug}-sync", "status" => 1, "bb_service_workspace" => ${world.ids.workspace}])->save();`);
});

Given('{string} leads another workspace', async ({}, account: string) => {
  guestSlug = `${world!.slug}-guest`;
  php(
    [
      '$etm = \\Drupal::entityTypeManager();',
      `$lead = current($etm->getStorage("user")->loadByProperties(["name" => "${account}"]));`,
      `$owner = $etm->getStorage("user")->create(["name" => "${guestSlug}-owner", "status" => 1]); $owner->save();`,
      `$w = $etm->getStorage("bb_workspace")->create(["name" => "${guestSlug}", "slug" => "${guestSlug}", "owner_user_id" => $owner->id()]); $w->save();`,
      '\\Drupal\\og\\Og::createMembership($w, $lead)->setRoles([$etm->getStorage("og_role")->load("bb_workspace-bb_workspace-lead")])->save();',
    ].join(' '),
  );
});

When('I create an invitation code for the other workspace', async ({ page }) => {
  const dialog = await openSharing(page, SHARE);
  await dialog.getByLabel('Sync account').selectOption({ label: `${world!.slug}-sync` });
  await dialog.getByLabel('Workspace handle').fill(guestSlug!);
  await dialog.getByRole('button', { name: 'Create code' }).click();
  await expect(openDialog(page)).toContainText('shown once');
  invitation = await commandText(openDialog(page), 'Copy the invitation code');
  expect(invitation.length).toBeGreaterThan(30);
});

When('I open the other workspace Settings', async ({ page }) => {
  expect((await page.goto(`/${guestSlug}/settings`))?.status()).toBe(200);
});

When('I enter the invitation code', async ({ page }) => {
  const dialog = await openSharing(page, JOIN);
  await dialog.getByLabel('Invitation code').fill(invitation);
  await dialog.getByRole('button', { name: 'Continue' }).click();
});

Then('the dialog asks to attach to the network of my workspace', async ({ page }) => {
  await expect(openDialog(page)).toContainText(`the private network of ${world!.names.workspace}?`);
});

When('I confirm the network', async ({ page }) => {
  await openDialog(page).getByRole('button', { name: 'Attach' }).click();
  await expect(openDialog(page)).toHaveCount(0);
});

Then('the VPN login server is locked to {string}', async ({ page }, value: string) => {
  const field = settingsForm(page).getByLabel('VPN login server', { exact: true });
  await expect(field).toHaveValue(value);
  await expect(field).toBeDisabled();
});

Then('the VPN login server is empty and editable', async ({ page }) => {
  const field = settingsForm(page).getByLabel('VPN login server', { exact: true });
  await expect(field).toHaveValue('');
  await expect(field).toBeEditable();
});

Then('the shared network lists the other workspace', async ({ page }) => {
  await expect(await openSharing(page, SHARE)).toContainText(`${guestSlug} is attached.`);
});

Then('the shared network lists no workspace', async ({ page }) => {
  await expect(await openSharing(page, SHARE)).not.toContainText('is attached.');
});

When('I detach the other workspace', async ({ page }) => {
  const dialog = await openSharing(page, SHARE);
  await dialog.getByRole('button', { name: `Detach ${guestSlug}` }).click();
});

When('I detach from the network', async ({ page }) => {
  const dialog = await openSharing(page, DETACH);
  await dialog.getByRole('button', { name: 'Detach' }).click();
});

Then('a toast confirms that the other workspace is detached', async ({ page }) => {
  await expect(page.locator('#messages-status')).toContainText(`${guestSlug} is detached from the private network.`);
});
