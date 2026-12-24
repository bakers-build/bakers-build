<?php

/**
 * @file
 * Site changes of tests/e2e/vpn/run.sh, in the recipe-test world.
 *
 * `drush php:script tests/e2e/vpn/world.php -- <action> [<login server>]`.
 * `own` sets the workspace's own login server and prints the secrets the run
 * needs; `server` only sets it, or clears it without one. `ssh-user` sets the
 * SSH user of north-bot-runner to its argument. `attach` gives
 * Southside a machine of south-contributor and attaches it, `detach` ends that.
 */

declare(strict_types=1);

use Drupal\bb_api_key\ApiKeyManager;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Access\VpnSharing;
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
$sharing = \Drupal::service(VpnSharing::class);
$south = $entities->loadEntityByUuid('bb_workspace', 'dbc60000-0000-4000-8000-000000000002');
$south_people = $storage('user')->loadByProperties(['name' => 'south-contributor']);
$south_person = reset($south_people);
$south_runner = ['conductor_id' => 'vpn-e2e-south'];
$south_machine = ['host_key' => 'south-box'];
$south_key = ['owner_id' => $south_person->id(), 'label' => 'vpn-e2e-south'];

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

  case 'ssh-user':
    $machine->set('ssh_user', $own_server)->save();
    break;

  case 'leave':
    $seat('blocked');
    break;

  case 'block':
    // The network still knows the device under the earlier e-mail.
    $lead->setEmail('north-lead-moved@example.test')->block()->save();
    break;

  case 'attach':
    $south_box = $storage('bb_machine')->create($south_machine + [
      'name' => 'south-box',
      'owner_user_id' => $south_person->id(),
      'vpn_opt_in' => TRUE,
    ]);
    $south_box->save();
    $storage('bb_conductor')->create($south_runner + [
      'label' => 'vpn-e2e-south',
      'owner_user_id' => $south_person->id(),
      'machine' => $south_box->id(),
      'project_id' => $entities->loadEntityByUuid('bb_project', 'edc03624-629b-5606-b650-0a1dbf8ea9ad')->id(),
    ])->save();
    // A key is created by its own account.
    \Drupal::service('account_switcher')->switchTo($south_person);
    $key = \Drupal::service(ApiKeyManager::class)->create($south_person, 'vpn-e2e-south', time() + 2 * 86400);
    \Drupal::service('account_switcher')->switchBack();
    $workspace->set('vpn_sync_account', $bot->id())->save();
    $sharing->attach($south, $sharing->invite($workspace, $south->getSlug()));
    print json_encode([
      'key_id' => $key['consumer']->get('client_id')->value,
      'key_secret' => $key['secret'],
    ]);
    break;

  case 'detach':
    $sharing->detach($south);
    break;

  case 'restore':
    $machine->set('ssh_user', 'bakers')->save();
    $lead->setEmail('north-lead@example.test')->activate()->save();
    $seat('active');
    $storage('bb_conductor')->delete($storage('bb_conductor')->loadByProperties($runner));
    $storage('consumer')->delete($storage('consumer')->loadByProperties(['owner_id' => $bot->id(), 'label' => 'vpn-e2e']));
    $sharing->detach($south);
    $storage('bb_conductor')->delete($storage('bb_conductor')->loadByProperties($south_runner));
    $storage('bb_machine')->delete($storage('bb_machine')->loadByProperties($south_machine));
    $storage('consumer')->delete($storage('consumer')->loadByProperties($south_key));
    $workspace->set('vpn_login_server', NULL)->set('vpn_sync_account', NULL)->save();
    break;

  default:
    throw new \InvalidArgumentException("unknown action '$action'");
}
