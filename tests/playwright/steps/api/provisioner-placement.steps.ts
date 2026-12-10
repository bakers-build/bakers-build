// A provisioner service account places projects in a team a person made, once
// one of its bots is in that team. The world (a person-led workspace with a
// provisioner key, and a second workspace) is built through drush and removed
// after each scenario; the provisioner itself acts only over /mcp and JSON:API.
import { randomUUID } from 'node:crypto';
import { createBdd } from 'playwright-bdd';
import type { APIRequestContext, APIResponse } from '@playwright/test';
import { test, expect } from '../../bdd.fixtures';
import { php } from '../../support/drush';
import { callTool } from '../../support/mcp';
import { removeWorkspace } from '../../support/disposable-workspace';

const { Given, When, Then, After } = createBdd(test);

interface Key { clientId: string; secret: string }

interface PlacementWorld {
  slugs: string[];
  suffix: string;
  personTeam: string;
  otherTeam: string;
  group: string;
  existing: string;
  existingTeam: string;
  provisioner: Key;
  /** Sent on writes; the server requires the bakers CLI there. */
  client?: string;
  bot?: Key;
  created?: string;
  response?: APIResponse;
}

let world: PlacementWorld | undefined;

After({ tags: '@feature:provisioner-placement' }, async () => {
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
    `$g = $etm->getStorage("bb_group")->create(["name" => "Provisioner group ${suffix}", "workspace_id" => $w->id(), "owner_user_id" => $admin->id()]); $g->save();`,
    `$p = $etm->getStorage("bb_project")->create(["name" => "Existing ${suffix}", "group_id" => $g->id(), "owner_user_id" => $admin->id(), "teams" => [$second->id()]]); $p->save();`,
    `$issued = \\Drupal::service(\\Drupal\\bb_api_key\\ServiceAccountManager::class)->create($w, $home, "prov-${suffix}", "contributor", "member", gmdate("Y-m-d", time() + 7 * 86400), $admin, "", TRUE);`,
    '\\Drupal::service("cache.static")->deleteAll();',
    'print json_encode(["person" => $person->uuid(), "second" => $second->uuid(), "other" => $other->uuid(), "group" => $g->uuid(), "existing" => $p->uuid(), "clientId" => $issued["consumer"]->get("client_id")->value, "secret" => $issued["secret"]]);',
  ].join(' '));
  const parsed = JSON.parse(out);
  world = {
    slugs: [slug, otherSlug],
    suffix,
    personTeam: parsed.person,
    otherTeam: parsed.other,
    group: parsed.group,
    existing: parsed.existing,
    existingTeam: parsed.second,
    provisioner: { clientId: parsed.clientId, secret: parsed.secret },
  };
});

Given('the provisioner speaks as the bakers CLI {string}', ({}, version: string) => {
  requireWorld().client = `bakers/${version}`;
});

When("the provisioner adds a bot to the person's team", async ({ playwright, baseURL }) => {
  const w = requireWorld();
  // The key itself is the /mcp bearer, as krew sends it.
  const mcp = await playwright.request.newContext({
    baseURL, ignoreHTTPSErrors: true,
    extraHTTPHeaders: { Authorization: `Bearer ${w.provisioner.clientId}:${w.provisioner.secret}` },
  });
  try {
    const result = await callTool(mcp, 'bakers_service_account_create', {
      team: w.personTeam, name: `pm-${w.suffix}`, workspace_role: 'contributor', team_role: 'member',
    });
    expect(result.isError, result.message).toBe(false);
    const bot = result.structuredContent as { client_id: string; secret: string };
    w.bot = { clientId: bot.client_id, secret: bot.secret };
  } finally {
    await mcp.dispose();
  }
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

Then("the provisioner's request answers {int}", async ({}, status: number) => {
  const response = requireWorld().response;
  expect(response, 'A provisioner request must precede the assertion').toBeDefined();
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
