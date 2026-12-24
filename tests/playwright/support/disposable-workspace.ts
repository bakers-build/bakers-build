// Removes a disposable workspace built through drush, with everything in it:
// webhooks, tickets, projects, groups, service accounts, teams, its owner and the
// `<slug>-member` account. Registers no steps.
// Consumers: service-accounts.steps.ts, provisioner-placement.steps.ts, settings-tabs.steps.ts.
import { phpWithRetry } from './drush';

export async function removeWorkspace(slug: string): Promise<void> {
  // shortcut: retries MySQL 1412 in teardown; the concurrent cache_entity DDL is unidentified — find and serialize it if 1412 appears outside teardown.
  await phpWithRetry(
    [
      '$transaction = \\Drupal::database()->startTransaction(); try {',
      '$etm = \\Drupal::entityTypeManager();',
      `$w = current($etm->getStorage("bb_workspace")->loadByProperties(["slug" => "${slug}"]));`,
      'if ($w) {',
      'foreach ($etm->getStorage("bb_webhook")->loadByProperties(["workspace_id" => $w->id()]) as $hook) { $hook->delete(); }',
      'foreach ($etm->getStorage("bb_group")->loadByProperties(["workspace_id" => $w->id()]) as $g) {',
      'foreach ($etm->getStorage("bb_project")->loadByProperties(["group_id" => $g->id()]) as $p) {',
      'foreach ($etm->getStorage("bb_ticket")->loadByProperties(["project_id" => $p->id()]) as $tk) { $tk->delete(); }',
      '$p->delete(); }',
      '$g->delete(); }',
      // A service account can never be deleted through the entity API
      // (ServiceAccountHooks::userPredelete() fails closed by design —
      // Disable is the sole lifecycle operation); this scenario-only
      // cleanup removes its keys and memberships, then purges the raw rows
      // instead of leaving a blocked account behind for every test run.
      'foreach ($etm->getStorage("user")->getQuery()->accessCheck(FALSE)->condition("bb_service_workspace", $w->id())->execute() as $uid) {',
      'foreach ($etm->getStorage("consumer")->loadByProperties(["owner_id" => $uid]) as $c) { $c->delete(); }',
      '$u = $etm->getStorage("user")->load($uid);',
      'foreach (\\Drupal\\og\\Og::getMemberships($u, \\Drupal\\og\\OgMembershipInterface::ALL_STATES) as $m) { $m->delete(); }',
      '\\Drupal::database()->delete("users")->condition("uid", $uid)->execute();',
      '\\Drupal::database()->delete("users_field_data")->condition("uid", $uid)->execute();',
      '$etm->getStorage("user")->resetCache([$uid]);',
      '}',
      'foreach ($etm->getStorage("bb_team")->loadByProperties(["workspace_id" => $w->id()]) as $t) { $t->delete(); }',
      '$admin = $w->get("owner_user_id")->target_id;',
      '$w->delete();',
      'if ($admin) { $etm->getStorage("user")->load($admin)?->delete(); }',
      // Never load(0): without a member that would delete the anonymous user.
      `$m = current($etm->getStorage("user")->getQuery()->accessCheck(FALSE)->condition("name", "${slug}-member")->execute());`,
      'if ($m) { $etm->getStorage("user")->load($m)?->delete(); } }',
      '} catch (\\Throwable $error) { $transaction->rollBack(); throw $error; }',
    ].join(' '),
    ['1412 Table definition has changed'],
  );
}
