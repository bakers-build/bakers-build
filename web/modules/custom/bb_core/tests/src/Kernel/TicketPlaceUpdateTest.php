<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The update gives tickets that already ran their place on a machine.
 */
#[Group('bb_core')]
final class TicketPlaceUpdateTest extends ClaimKernelTestBase {

  /**
   * Open tickets get the machine of their latest run that did not expire.
   */
  public function testOpenTicketsTakeTheMachineOfTheirLatestRun(): void {
    $this->installEntitySchema('bb_machine');
    $etm = $this->container->get('entity_type.manager');
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    $machines = $conductors = [];
    foreach (['old', 'new'] as $name) {
      $machine = $etm->getStorage('bb_machine')->create([
        'name' => $name,
        'host_key' => $name,
        'owner_user_id' => $owner->id(),
      ]);
      $machine->save();
      $machines[$name] = (int) $machine->id();
      $conductors[$name] = $this->createConductor($owner, 'node-' . $name);
      $conductors[$name]->set('machine', $machine->id())->save();
    }
    $run = function (BbTicketInterface $ticket, string $on, string $state) use ($conductors): void {
      $this->seedRun($ticket, 'working', $state)->set('conductor_id', $conductors[$on]->id())->save();
    };
    $tickets = [];
    foreach (['moved', 'expired', 'frozen', 'closed', 'never'] as $name) {
      $tickets[$name] = $this->seedAssignedTicket('working', $name);
    }
    $run($tickets['moved'], 'old', 'done');
    $run($tickets['moved'], 'new', 'done');
    $run($tickets['expired'], 'old', 'done');
    $run($tickets['expired'], 'new', 'expired');
    $run($tickets['frozen'], 'old', 'done');
    $run($tickets['closed'], 'old', 'done');
    $tickets['frozen']->set('frozen', TRUE)->save();
    $tickets['closed']->set('state', 'done')->save();
    $changed = (int) $this->reloadTicket($tickets['moved'])->get('changed')->value;

    $updates = $this->container->get('entity.definition_update_manager');
    $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('place_machine', 'bb_ticket'));
    $this->container->get('module_handler')->loadInclude('bb_core', 'install');
    bb_core_update_11013();
    require_once __DIR__ . '/../../../bb_core.post_update.php';
    bb_core_post_update_ticket_places();

    $places = array_map(
      fn (BbTicketInterface $ticket): int => (int) $this->reloadTicket($ticket)->get('place_machine')->target_id,
      $tickets,
    );
    self::assertSame([
      'moved' => $machines['new'],
      'expired' => $machines['old'],
      'frozen' => 0,
      'closed' => 0,
      'never' => 0,
    ], $places);
    self::assertSame($changed, (int) $this->reloadTicket($tickets['moved'])->get('changed')->value);
  }

}
