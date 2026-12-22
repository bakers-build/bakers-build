<?php

/**
 * @file
 * Site changes of tests/e2e/vpn/run.sh, in the recipe-test world.
 *
 * `drush php:script tests/e2e/vpn/world.php -- <action> <visibility file>`.
 * The entity hooks rewrite the visibility file, as in a deployed site.
 */

declare(strict_types=1);

use Drupal\Core\Site\Settings;
use Drupal\bb_core\Access\MachineVisibilityExport;
use Drupal\bb_core\Entity\BbWorkspace;

[$action, $file] = $extra;
// DDEV sets no visibility file; a stack does through VPN_VISIBILITY_FILE.
new Settings(['bb_vpn_visibility_file' => $file] + Settings::getAll());

$entities = \Drupal::service('entity.repository');
$storage = static fn (string $type) => \Drupal::entityTypeManager()->getStorage($type);
$machine = $entities->loadEntityByUuid('bb_machine', 'b0770000-0000-4000-8000-000000000001');
$lead = $entities->loadEntityByUuid('user', 'dbe50000-0000-4000-8000-000000000001');
$team = $entities->loadEntityByUuid('bb_team', '685a0000-0000-4000-8000-000000000006');
$workspace = $entities->loadEntityByUuid('bb_workspace', BbWorkspace::DEFAULT_UUID);
$seat = static function (string $state) use ($storage, $lead, $team): void {
  $seats = $storage('og_membership')->loadByProperties([
    'entity_type' => 'bb_team',
    'entity_id' => $team->id(),
    'uid' => $lead->id(),
  ]);
  reset($seats)->set('state', $state)->save();
};
$runner = ['conductor_id' => 'vpn-e2e'];

switch ($action) {
  case 'setup':
    $workspace->set('vpn_login_server', 'https://' . getenv('VPN_DOMAIN'))->save();
    $storage('bb_conductor')->create($runner + [
      'label' => 'vpn-e2e',
      'owner_user_id' => $machine->get('owner_user_id')->target_id,
      'machine' => $machine->id(),
      'project_id' => $entities->loadEntityByUuid('bb_project', '684a0000-0000-4000-8000-000000000003')->id(),
    ])->save();
    break;

  case 'leave':
    $seat('blocked');
    break;

  case 'block':
    $lead->block()->save();
    break;

  case 'restore':
    $lead->activate()->save();
    $seat('active');
    $storage('bb_conductor')->delete($storage('bb_conductor')->loadByProperties($runner));
    $workspace->set('vpn_login_server', NULL)->save();
    break;

  default:
    throw new \InvalidArgumentException("unknown action '$action'");
}
\Drupal::service(MachineVisibilityExport::class)->destruct();
