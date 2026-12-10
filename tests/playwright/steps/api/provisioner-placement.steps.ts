// A provisioner service account places projects in a team a person made, once
// one of its bots is in that team, and connects a webhook to a group it
// created or a lead granted it. A lead hands its groups to a successor. The
// world (a person-led workspace with a provisioner key, and a second
// workspace) is built through drush and removed after each scenario; the
// provisioners act only over /mcp and JSON:API, the lead through the UI.
import { randomUUID } from 'node:crypto';
import { createBdd } from 'playwright-bdd';
import type { APIRequestContext, APIResponse, PlaywrightWorkerArgs } from '@playwright/test';
import { test, expect } from '../../bdd.fixtures';
import { php } from '../../support/drush';
import { callTool } from '../../support/mcp';
import { removeWorkspace } from '../../support/disposable-workspace';
import { PAGE_HEADER_ISLAND } from '../../support/shell';

const { Given, When, Then, After } = createBdd(test);

interface Key { clientId: string; secret: string }

interface PlacementWorld {
  slugs: string[];
  suffix: string;
  adminUid: string;
  workspace: string;
  otherWorkspace: string;
  otherGroup: string;
  personTeam: string;
  otherTeam: string;
  group: string;
  existing: string;
  existingTeam: string;
  provisioner: Key;
  provisionerName: string;
  homeTeam: string;
  successor?: Key & { name: string };
  /** Sent on writes; the server requires the bakers CLI there. */
  client?: string;
  bot?: Key;
  created?: string;
  /** The group the provisioner created itself. */
  ownGroup?: string;
  response?: APIResponse;
  /** Who sent `response`: provisioner or successor. */
  responseBy?: string;
  pageStatus?: number;
}

let world: PlacementWorld | undefined;

After({ tags: '@feature:provisioner-placement or @feature:provisioner-webhooks or @feature:provisioner-hand-over' }, async () => {
  const slugs = world?.slugs ?? [];
  world = undefined;
  for (const slug of slugs) await removeWorkspace(slug);
});

function requireWorld(): PlacementWorld {
  if (!world) throw new Error('No disposable provisioner workspace was built.');
  return world;
}

/** A Bearer token for a managed key, from the client-credentials grant. */
async function tokenOf(request: APIRequestContext, baseURL: string | undefined, key: Key): Promise<string> {
  const response = await request.post(`${baseURL}/oauth/token`, {
    form: { grant_type: 'client_credentials', client_id: key.clientId, client_secret: key.secret },
  });
  expect(response.ok(), await response.text()).toBe(true);
  return (await response.json()).access_token;
}

/** A JSON:API write or read as the key's account. */
async function asKey(request: APIRequestContext, baseURL: string | undefined, key: Key, method: string, path: string, data?: unknown): Promise<APIResponse> {
  const token = await tokenOf(request, baseURL, key);
  if (world) world.responseBy = key === world.successor ? 'successor' : 'provisioner';
  return request.fetch(`${baseURL}${path}`, {
    method,
    data,
    headers: {
      Authorization: `Bearer ${token}`, Accept: 'application/vnd.api+json', 'Content-Type': 'application/vnd.api+json',
      ...(world?.client ? { 'X-Bakers-Client': world.client } : {}),
    },
  });
}

/** The JSON:API body creating a project in the world's group and the team. */
function projectDocument(name: string, team: string): unknown {
  return { data: { type: 'bb_project--bb_project', attributes: { name }, relationships: {
    group_id: { data: { type: 'bb_group--bb_group', id: requireWorld().group } },
    teams: { data: [{ type: 'bb_team--bb_team', id: team }] },
  } } };
}

Given('a person leads a disposable workspace with a provisioner key', async () => {
  const suffix = randomUUID().slice(0, 8);
  const slug = `prov-${suffix}`;
  const otherSlug = `prov-other-${suffix}`;
  const out = php([
    '$etm = \\Drupal::entityTypeManager();',
    '$lead = function ($w) use ($etm) { $a = $etm->getStorage("user")->load($w->get("owner_user_id")->target_id); ($m = \\Drupal\\og\\Og::getMembership($w, $a, \\Drupal\\og\\OgMembershipInterface::ALL_STATES)) ?? ($m = \\Drupal\\og\\Og::createMembership($w, $a)); $m->setRoles([$etm->getStorage("og_role")->load("bb_workspace-bb_workspace-lead")])->setState(\\Drupal\\og\\OgMembershipInterface::STATE_ACTIVE)->save(); return $a; };',
    '$world = function ($slug, $name) use ($etm, $lead) { $a = $etm->getStorage("user")->create(["name" => "$slug-admin", "status" => 1, "field_onboarding_completed" => TRUE]); $a->save(); $w = $etm->getStorage("bb_workspace")->create(["name" => $name, "slug" => $slug, "owner_user_id" => $a->id()]); $w->save(); $lead($w); return [$w, $a]; };',
    '$team = function ($w, $a, $name) use ($etm) { $t = $etm->getStorage("bb_team")->create(["name" => $name, "workspace_id" => $w->id(), "owner_user_id" => $a->id()]); $t->save(); return $t; };',
    `[$w, $admin] = $world("${slug}", "Provisioner ${suffix}");`,
    `[$ow, $oadmin] = $world("${otherSlug}", "Other ${suffix}");`,
    `$home = $team($w, $admin, "Provisioning home ${suffix}");`,
    `$person = $team($w, $admin, "Person crew ${suffix}");`,
    `$second = $team($w, $admin, "Second crew ${suffix}");`,
    `$other = $team($ow, $oadmin, "Other crew ${suffix}");`,
    `$og = $etm->getStorage("bb_group")->create(["name" => "Other group ${suffix}", "workspace_id" => $ow->id(), "owner_user_id" => $oadmin->id()]); $og->save();`,
    `$g = $etm->getStorage("bb_group")->create(["name" => "Provisioner group ${suffix}", "workspace_id" => $w->id(), "owner_user_id" => $admin->id()]); $g->save();`,
    `$p = $etm->getStorage("bb_project")->create(["name" => "Existing ${suffix}", "group_id" => $g->id(), "owner_user_id" => $admin->id(), "teams" => [$second->id()]]); $p->save();`,
    `$issued = \\Drupal::service(\\Drupal\\bb_api_key\\ServiceAccountManager::class)->create($w, $home, "prov-${suffix}", "contributor", "member", gmdate("Y-m-d", time() + 7 * 86400), $admin, "", TRUE);`,
    '\\Drupal::service("cache.static")->deleteAll();',
    'print json_encode(["admin" => $admin->id(), "workspace" => $w->uuid(), "otherWorkspace" => $ow->uuid(), "otherGroup" => $og->uuid(), "person" => $person->uuid(), "second" => $second->uuid(), "other" => $other->uuid(), "group" => $g->uuid(), "existing" => $p->uuid(), "home" => $home->uuid(), "name" => $issued["user"]->getAccountName(), "clientId" => $issued["consumer"]->get("client_id")->value, "secret" => $issued["secret"]]);',
  ].join(' '));
  const parsed = JSON.parse(out);
  world = {
    slugs: [slug, otherSlug],
    suffix,
    adminUid: String(parsed.admin),
    workspace: parsed.workspace,
    otherWorkspace: parsed.otherWorkspace,
    otherGroup: parsed.otherGroup,
    personTeam: parsed.person,
    otherTeam: parsed.other,
    group: parsed.group,
    existing: parsed.existing,
    existingTeam: parsed.second,
    provisioner: { clientId: parsed.clientId, secret: parsed.secret },
    provisionerName: parsed.name,
    homeTeam: parsed.home,
  };
});

Given('the provisioner speaks as the bakers CLI {string}', ({}, version: string) => {
  requireWorld().client = `bakers/${version}`;
});

/** Calls a bakers tool on /mcp with the provisioner's key as the bearer, as krew sends it. */
async function provisionerTool(playwright: PlaywrightWorkerArgs['playwright'], baseURL: string | undefined, tool: string, args: Record<string, unknown>): Promise<Record<string, unknown>> {
  const w = requireWorld();
  const mcp = await playwright.request.newContext({
    baseURL, ignoreHTTPSErrors: true,
    extraHTTPHeaders: { Authorization: `Bearer ${w.provisioner.clientId}:${w.provisioner.secret}` },
  });
  try {
    const result = await callTool(mcp, tool, args);
    expect(result.isError, result.message).toBe(false);
    return result.structuredContent as Record<string, unknown>;
  } finally {
    await mcp.dispose();
  }
}

/** The JSON:API body creating a webhook of a group. */
function webhookDocument(name: string, workspace: string, group: string): unknown {
  return { data: { type: 'bb_webhook--bb_webhook', attributes: { name, url: `https://hooks.example.com/${name}`, enabled: true }, relationships: {
    workspace_id: { data: { type: 'bb_workspace--bb_workspace', id: workspace } },
    group_id: { data: { type: 'bb_group--bb_group', id: group } },
  } } };
}

When("the provisioner adds a bot to the person's team", async ({ playwright, baseURL }) => {
  const w = requireWorld();
  const bot = await provisionerTool(playwright, baseURL, 'bakers_service_account_create', {
    team: w.personTeam, name: `pm-${w.suffix}`, workspace_role: 'contributor', team_role: 'member',
  });
  w.bot = { clientId: String(bot.client_id), secret: String(bot.secret) };
});

Given('the provisioner creates a group', async ({ playwright, baseURL }) => {
  const w = requireWorld();
  const group = await provisionerTool(playwright, baseURL, 'bakers_group_create', { workspace: w.workspace, name: `Provisioned ${w.suffix}` });
  w.ownGroup = String(group.uuid);
});

When('the provisioner creates the webhook {string} for its group', async ({ request, baseURL }, name: string) => {
  const w = requireWorld();
  expect(w.ownGroup, 'The provisioner must have created a group').toBeDefined();
  w.response = await asKey(request, baseURL, w.provisioner, 'POST', '/jsonapi/bb_webhook/bb_webhook', webhookDocument(name, w.workspace, w.ownGroup!));
});

When("the provisioner creates the webhook {string} for another workspace's group", async ({ request, baseURL }, name: string) => {
  const w = requireWorld();
  w.response = await asKey(request, baseURL, w.provisioner, 'POST', '/jsonapi/bb_webhook/bb_webhook', webhookDocument(name, w.otherWorkspace, w.otherGroup));
});

Then("the provisioner's webhook carries no secret", async () => {
  const document = await requireWorld().response!.json();
  expect(document.data.attributes).not.toHaveProperty('secret');
});

Given("I am signed in as the lead of the provisioner's workspace", async ({ page, authProvider }) => {
  await authProvider.login(page, requireWorld().adminUid);
});

When("I open the Webhooks tab of the provisioner's group", async ({ page }) => {
  const w = requireWorld();
  const path = php(
    `$g = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_group", "${w.ownGroup}");` +
      ' print \\Drupal\\Core\\Url::fromRoute("view.bb_webhooks.group_list", ["bb_workspace" => $g->get("workspace_id")->entity->getSlug()] + $g->toUrl()->getRouteParameters())->toString();',
  );
  const response = await page.goto(path);
  expect(response?.status() ?? 0).toBeLessThan(400);
  await expect(page.locator(PAGE_HEADER_ISLAND).getByRole('link', { name: 'Webhooks', exact: true })).toHaveAttribute('aria-current', /page|true/);
});

Then('no webhook named {string} exists', ({}, name: string) => {
  expect(php(`print count(\\Drupal::entityTypeManager()->getStorage("bb_webhook")->loadByProperties(["name" => "${name}"]));`)).toBe('0');
});

When("the provisioner creates a project in the person's team", async ({ request, baseURL }) => {
  const w = requireWorld();
  w.response = await asKey(request, baseURL, w.provisioner, 'POST', '/jsonapi/bb_project/bb_project', projectDocument(`Placed ${w.suffix}`, w.personTeam));
  if (w.response.status() === 201) w.created = (await w.response.json()).data.id;
});

When("the provisioner creates a project in another workspace's team", async ({ request, baseURL }) => {
  const w = requireWorld();
  w.response = await asKey(request, baseURL, w.provisioner, 'POST', '/jsonapi/bb_project/bb_project', projectDocument(`Foreign ${w.suffix}`, w.otherTeam));
});

When("the provisioner adds the person's team to the existing project", async ({ request, baseURL }) => {
  const w = requireWorld();
  w.response = await asKey(request, baseURL, w.provisioner, 'PATCH', `/jsonapi/bb_project/bb_project/${w.existing}`, {
    data: { type: 'bb_project--bb_project', id: w.existing, relationships: { teams: { data: [
      { type: 'bb_team--bb_team', id: w.existingTeam },
      { type: 'bb_team--bb_team', id: w.personTeam },
    ] } } },
  });
});

Then("the {word}'s request answers {int}", async ({}, actor: string, status: number) => {
  const { response, responseBy } = requireWorld();
  expect(response, 'A provisioner request must precede the assertion').toBeDefined();
  expect(responseBy ?? 'provisioner', 'The last request came from someone else').toBe(actor);
  expect(response!.status(), await response!.text()).toBe(status);
});

Then("the provisioner's error mentions {string}", async ({}, fragment: string) => {
  const document = await requireWorld().response!.json();
  expect(JSON.stringify(document.errors)).toContain(fragment);
});

Then('the bot lists the new and the existing project', async ({ request, baseURL }) => {
  const w = requireWorld();
  expect(w.bot, 'The provisioner must have added a bot').toBeDefined();
  const response = await asKey(request, baseURL, w.bot!, 'GET', '/jsonapi/bb_project/bb_project');
  expect(response.status(), await response.text()).toBe(200);
  const ids = (await response.json()).data.map((row: { id: string }) => row.id);
  expect(ids).toEqual(expect.arrayContaining([w.created, w.existing]));
});

Then('no project of that name exists', () => {
  const name = `Foreign ${requireWorld().suffix}`;
  expect(php(`print count(\\Drupal::entityTypeManager()->getStorage("bb_project")->loadByProperties(["name" => "${name}"]));`)).toBe('0');
});

/** Runs PHP with `$g`, the person's group, and `$w`, the world's workspace. */
function inPersonsGroup(code: string): string {
  const w = requireWorld();
  return php(
    `$etm = \\Drupal::entityTypeManager(); $repo = \\Drupal::service("entity.repository");` +
      ` $g = $repo->loadEntityByUuid("bb_group", "${w.group}"); $w = $repo->loadEntityByUuid("bb_workspace", "${w.workspace}"); ${code}`,
  );
}

/** The internal path of a route of the world's workspace, as a link would carry it. */
function routePath(route: string, parameters: string): string {
  return inPersonsGroup(`print \\Drupal\\Core\\Url::fromRoute("${route}", ["bb_workspace" => $w->getSlug()] + ${parameters})->toString();`);
}

When("the provisioner creates the webhook {string} for the person's group", async ({ request, baseURL }, name: string) => {
  const w = requireWorld();
  w.response = await asKey(request, baseURL, w.provisioner, 'POST', '/jsonapi/bb_webhook/bb_webhook', webhookDocument(name, w.workspace, w.group));
});

When("the successor creates the webhook {string} for the provisioner's group", async ({ request, baseURL }, name: string) => {
  const w = requireWorld();
  expect(w.successor, 'A successor provisioner must exist').toBeDefined();
  w.response = await asKey(request, baseURL, w.successor!, 'POST', '/jsonapi/bb_webhook/bb_webhook', webhookDocument(name, w.workspace, w.ownGroup!));
});

When('the provisioner renames the webhook {string}', async ({ request, baseURL }, name: string) => {
  const w = requireWorld();
  const uuid = php(`print current(\\Drupal::entityTypeManager()->getStorage("bb_webhook")->loadByProperties(["name" => "${name}"]))->uuid();`);
  w.response = await asKey(request, baseURL, w.provisioner, 'PATCH', `/jsonapi/bb_webhook/bb_webhook/${uuid}`, {
    data: { type: 'bb_webhook--bb_webhook', id: uuid, attributes: { name: `${name}-renamed` } },
  });
});

Then("the provisioner lists no webhook of the person's group", async ({ request, baseURL }) => {
  const w = requireWorld();
  const response = await asKey(request, baseURL, w.provisioner, 'GET', '/jsonapi/bb_webhook/bb_webhook');
  expect(response.status(), await response.text()).toBe(200);
  const groups = (await response.json()).data.map((row: { relationships: { group_id: { data?: { id: string } } } }) => row.relationships.group_id.data?.id);
  expect(groups).not.toContain(w.group);
});

Given("a lead granted the provisioner the webhooks of the person's group", () => {
  inPersonsGroup(`$u = current($etm->getStorage("user")->loadByProperties(["name" => "${requireWorld().provisionerName}"])); $g->set("webhook_provisioners", [$u->id()])->save();`);
});

When('I {word} the provisioner under Webhook provisioners on the person\'s group', async ({ page }, action: string) => {
  expect(['tick', 'untick']).toContain(action);
  const response = await page.goto(routePath('bb_core.bb_group.settings', '["bb_group" => $g->id()]'));
  expect(response?.status() ?? 0).toBeLessThan(400);
  const box = page.getByRole('checkbox', { name: requireWorld().provisionerName });
  await (action === 'tick' ? box.check() : box.uncheck());
  await page.getByRole('button', { name: 'Save' }).click();
  await page.waitForLoadState('load');
  const granted = inPersonsGroup(`print count($etm->getStorage("bb_group")->loadUnchanged($g->id())->get("webhook_provisioners"));`);
  expect(granted).toBe(action === 'tick' ? '1' : '0');
});

When("a ticket is filed in the person's group", () => {
  inPersonsGroup(
    `$p = current($etm->getStorage("bb_project")->loadByProperties(["group_id" => $g->id()]));` +
      ` $etm->getStorage("bb_ticket")->create(["title" => "Webhook trigger", "workflow" => "bb_work", "project_id" => $p->id(), "owner_user_id" => $g->get("owner_user_id")->target_id])->save();`,
  );
});

Then('a delivery to the webhook {string} is queued', ({}, name: string) => {
  const queued = php(
    `$id = (int) current(\\Drupal::entityTypeManager()->getStorage("bb_webhook")->loadByProperties(["name" => "${name}"]))->id();` +
      ' $n = 0; foreach (\\Drupal::database()->select("queue", "q")->fields("q", ["data"])->condition("name", "bb_webhook_delivery")->execute()->fetchCol() as $data) { $n += (int) (unserialize($data)["webhook"] === $id); } print $n;',
  );
  expect(Number(queued)).toBeGreaterThan(0);
});

Given('a second provisioner key exists in that workspace', () => {
  const w = requireWorld();
  const out = inPersonsGroup(
    `$home = \\Drupal::service("entity.repository")->loadEntityByUuid("bb_team", "${w.homeTeam}"); $admin = $etm->getStorage("user")->load($w->get("owner_user_id")->target_id);` +
      ` $issued = \\Drupal::service(\\Drupal\\bb_api_key\\ServiceAccountManager::class)->create($w, $home, "next-${w.suffix}", "contributor", "member", gmdate("Y-m-d", time() + 7 * 86400), $admin, "", TRUE);` +
      ' print json_encode(["name" => $issued["user"]->getAccountName(), "clientId" => $issued["consumer"]->get("client_id")->value, "secret" => $issued["secret"]]);',
  );
  const parsed = JSON.parse(out);
  w.successor = { name: parsed.name, clientId: parsed.clientId, secret: parsed.secret };
});

When("I hand over what the provisioner owns to the successor", async ({ page }) => {
  const w = requireWorld();
  await page.goto(`/${w.slugs[0]}/settings/service-accounts`);
  await page.getByLabel(`Actions for ${w.provisionerName}`).click();
  await page.getByRole('menuitem', { name: 'Hand over' }).click();
  await page.getByLabel('New owner').selectOption({ label: w.successor!.name });
  await page.getByRole('button', { name: 'Hand over' }).click();
  await expect(page.getByRole('button', { name: 'Hand over' })).toHaveCount(0);
});

Given("I am signed in as a contributor of the provisioner's workspace", async ({ page, authProvider }) => {
  const uid = inPersonsGroup(
    `$a = $etm->getStorage("user")->create(["name" => $w->getSlug() . "-member", "status" => 1, "field_onboarding_completed" => TRUE]); $a->save();` +
      ' \\Drupal\\og\\Og::createMembership($w, $a)->setRoles([$etm->getStorage("og_role")->load("bb_workspace-bb_workspace-contributor")])->save(); print $a->id();',
  );
  await authProvider.login(page, uid);
});

When("I request the provisioner's hand-over page", async ({ page }) => {
  const w = requireWorld();
  const response = await page.goto(routePath('bb_api_key.service_account.hand_over', `["user" => current($etm->getStorage("user")->loadByProperties(["name" => "${w.provisionerName}"]))->id()]`));
  w.pageStatus = response?.status() ?? 0;
});

Then('the hand-over page is denied', () => {
  expect(requireWorld().pageStatus).toBe(403);
});
