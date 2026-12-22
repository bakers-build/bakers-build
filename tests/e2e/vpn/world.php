<?php

/**
 * @file
 * Site changes of tests/e2e/vpn/run.sh, in the recipe-test world.
 *
 * `drush php:script tests/e2e/vpn/world.php -- <action> [<login server>]`.
 * `own` sets the workspace's own login server and prints the secrets the run
 * needs; `server` only sets it, or clears it without one.
 */

declare(strict_types=1);

use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Entity\BbWorkspace;
use Drupal\bb_core\Install\VpnConsumer;

[$action, $own_server] = $extra + [1 => NULL];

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
$bot = $machine->get('owner_user_id')->entity;

switch ($action) {
  case 'own':
    $workspace->set('vpn_login_server', $own_server)->save();
    $storage('bb_conductor')->create($runner + [
      'label' => 'vpn-e2e',
      'owner_user_id' => $bot->id(),
      'machine' => $machine->id(),
      'project_id' => $entities->loadEntityByUuid('bb_project', '684a0000-0000-4000-8000-000000000003')->id(),
    ])->save();
    $login_secret = VpnConsumer::issue($workspace);
    $key = \Drupal::service(ServiceAccountManager::class)->issueKey($bot, date('Y-m-d', time() + 2 * 86400), $lead, 'vpn-e2e');
    print json_encode([
      'machine_uuid' => $machine->uuid(),
      'login_id' => VpnConsumer::ofWorkspace($workspace)->get('client_id')->value,
      'login_secret' => $login_secret,
      'key_id' => $key['consumer']->get('client_id')->value,
      'key_secret' => $key['secret'],
    ]);
    break;

  case 'server':
    $workspace->set('vpn_login_server', $own_server)->save();
    break;

  case 'leave':
    $seat('blocked');
    break;

  case 'block':
    // The network still knows the device under the earlier e-mail.
    $lead->setEmail('north-lead-moved@example.test')->block()->save();
    break;

  case 'restore':
    $lead->setEmail('north-lead@example.test')->activate()->save();
    $seat('active');
    $storage('bb_conductor')->delete($storage('bb_conductor')->loadByProperties($runner));
    $storage('consumer')->delete($storage('consumer')->loadByProperties(['owner_id' => $bot->id(), 'label' => 'vpn-e2e']));
    $workspace->set('vpn_login_server', NULL)->save();
    break;

  default:
    throw new \InvalidArgumentException("unknown action '$action'");
}
