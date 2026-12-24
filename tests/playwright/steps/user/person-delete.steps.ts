import { randomUUID } from 'node:crypto';
import { createBdd } from 'playwright-bdd';
import type { Response } from '@playwright/test';
import { test, expect } from '../../bdd.fixtures';
import { removeWorkspace } from '../../support/disposable-workspace';
import { php } from '../../support/drush';

const { Given, When, Then, After } = createBdd(test);

interface Person {
  uid: string;
  name: string;
  workspace: string;
  ticketId: string;
  ticketPath: string;
}

let person: Person | undefined;
let response: Response | null = null;
let ownedSlug: string | undefined;

After({ tags: '@feature:person-delete' }, async () => {
  if (!person) return;
  const { uid, ticketId } = person;
  person = undefined;
  // Removes its owner, the person, too.
  if (ownedSlug) await removeWorkspace(ownedSlug);
  ownedSlug = undefined;
  php(
    [
      '$etm = \\Drupal::entityTypeManager();',
      `$etm->getStorage("bb_ticket")->load(${ticketId})?->delete();`,
      `foreach ($etm->getStorage("og_membership")->loadByProperties(["uid" => ${uid}]) as $m) { $m->delete(); }`,
      `$etm->getStorage("user")->load(${uid})?->setSyncing(TRUE)->delete();`,
    ].join(' '),
  );
});

function requirePerson(): Person {
  if (!person) throw new Error('No person was created in this scenario.');
  return person;
}

function deletePath(): string {
  return `/user/${requirePerson().uid}/cancel`;
}

Given('a person of the Northside workspace who wrote a ticket', async () => {
  const name = `leaver-${randomUUID().slice(0, 8)}`;
  const out = php(
    [
      '$etm = \\Drupal::entityTypeManager();',
      '$w = current($etm->getStorage("bb_workspace")->loadByProperties(["slug" => "bakers"]));',
      '$p = current($etm->getStorage("bb_project")->loadByProperties(["key" => "BB"]));',
      `$u = $etm->getStorage("user")->create(["name" => "${name}", "status" => 1, "field_onboarding_completed" => TRUE]); $u->save();`,
      '\\Drupal\\og\\Og::createMembership($w, $u)->save();',
      `$t = $etm->getStorage("bb_ticket")->create(["project_id" => $p->id(), "title" => "Written by ${name}", "workflow" => "bb_work", "owner_user_id" => $u->id()]); $t->save();`,
      'print json_encode(["uid" => $u->id(), "workspace" => $w->label(), "ticketId" => $t->id(), "ticketPath" => $t->toUrl()->toString()]);',
    ].join(' '),
  );
  person = { name, ...(JSON.parse(out) as Omit<Person, 'name'>) };
});

Given('that person owns a workspace', async () => {
  const { uid, name } = requirePerson();
  ownedSlug = `${name}-shop`;
  php(
    `\\Drupal::entityTypeManager()->getStorage("bb_workspace")->create(["name" => "${name} shop", "slug" => "${ownedSlug}", "owner_user_id" => ${uid}])->save();`,
  );
});

When('I choose Delete for that person in the people list', async ({ page }) => {
  const { uid } = requirePerson();
  await page.goto('/admin/people');
  const row = page.getByRole('row').filter({ has: page.locator(`a[href="/user/${uid}"]`) });
  await row.getByLabel(/^Actions/).click();
  await row.getByRole('menuitem', { name: 'Delete', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/user/${uid}/cancel`));
});

When('I open the delete page of that person', async ({ page }) => {
  response = await page.goto(deletePath());
});

Then(
  'the page names the person, their workspace and that 1 ticket will show {string}',
  async ({ page }, author: string) => {
    const { name, workspace } = requirePerson();
    const main = page.getByRole('main');
    await expect(main).toContainText(`${name} is signed out everywhere`);
    await expect(main).toContainText('This cannot be undone.');
    await expect(main).toContainText(workspace);
    await expect(main).toContainText(`shows "${author}" as author: 1 ticket`);
    await expect(main).toContainText("Billed worklogs lose the person's name too.");
  },
);

Then('the page names that workspace as the reason and offers no Delete', async ({ page }) => {
  await expect(page.getByRole('main')).toContainText(`${requirePerson().name} shop`);
  await expect(page.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0);
});

When('I confirm deleting that person', async ({ page }) => {
  await page.getByRole('button', { name: 'Delete', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0);
});

Then('a toast confirms that the person was deleted', async ({ page }) => {
  await expect(page.getByText(`The account of ${requirePerson().name} was deleted.`).first()).toBeVisible();
});

Then("that person's delete page no longer exists", async ({ page }) => {
  expect((await page.goto(deletePath()))?.status()).toBe(404);
});

Then("the person's ticket shows {string} as its author", async ({ page }, author: string) => {
  await page.goto(requirePerson().ticketPath);
  await expect(page.getByRole('main').getByText(author).first()).toBeVisible();
});

Then('deleting that person is denied', async ({ page }) => {
  expect(response?.status()).toBe(403);
  await expect(page.getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0);
});
