<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * The machines of a workspace's own private network, and who asks to join it.
 *
 * People are UUIDs. Which machines an account gets:
 * MachineVisibilityInterface::syncMachineIds().
 */
final class VpnNetwork {

  /**
   * How long a waiting login is offered to the sync, in seconds.
   */
  private const JOIN_TTL = 120;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MachineVisibilityInterface $visibility,
    private readonly VpnMembers $members,
    private readonly KeyValueExpirableFactoryInterface $keyValue,
  ) {}

  /**
   * The workspace's machines the sync of an account gets, by machine_id.
   *
   * @return list<array{machine_id: string, uuid: string, viewers: list<string>, login_id: string|null}>
   *   Each machine with its viewers among the active members, as UUIDs, and
   *   the ID of its waiting login. An ID registered twice is left out.
   */
  public function machines(BbWorkspaceInterface $workspace, AccountInterface $account): array {
    $members = $this->members->uuids($workspace);
    $machines = [];
    foreach (array_intersect_key($this->unique($workspace), array_flip($this->visibility->syncMachineIds($account))) as $machine) {
      $login_id = $this->joins()->get($this->joinKey($workspace, $machine));
      $machines[(string) $machine->get('host_key')->value] = [
        'machine_id' => (string) $machine->get('host_key')->value,
        'uuid' => (string) $machine->uuid(),
        'viewers' => array_values(array_intersect_key($members, array_flip($this->visibility->viewerIds($machine)))),
        'login_id' => is_string($login_id) ? $login_id : NULL,
      ];
    }
    ksort($machines);
    return array_values($machines);
  }

  /**
   * Offers a machine's waiting login to the sync; a newer one replaces it.
   *
   * @throws \DomainException
   *   When the machine's owner did not opt in, its ID is not unique in the
   *   workspace, or the login waits for another machine: whoever gets that
   *   machine can read its login ID.
   */
  public function requestJoin(BbWorkspaceInterface $workspace, BbMachineInterface $machine, string $login_id): void {
    if (!$this->visibility->mayJoinNetwork($machine)) {
      throw new \DomainException("The owner of this machine did not put it into the private network; they tick 'Private network' in the machine's Settings.");
    }
    if (!isset($this->unique($workspace)[(int) $machine->id()])) {
      throw new \DomainException('The machine ID of this runner is registered more than once in the workspace; give one machine another ID.');
    }
    $key = $this->joinKey($workspace, $machine);
    if (in_array($login_id, array_diff_key($this->joins()->getAll(), [$key => TRUE]), TRUE)) {
      throw new \DomainException('This login waits for another machine.');
    }
    $this->joins()->setWithExpire($key, $login_id, self::JOIN_TTL);
  }

  /**
   * The machines with a runner in the workspace whose ID no other one has.
   *
   * Owners register IDs independently, and node names ignore case, so a
   * duplicate could open another owner's machine.
   *
   * @return array<int, \Drupal\bb_core\Entity\BbMachineInterface>
   *   Machines by entity id.
   */
  private function unique(BbWorkspaceInterface $workspace): array {
    $runners = $this->entityTypeManager->getStorage('bb_conductor');
    $ids = $runners->getQuery()
      ->accessCheck(FALSE)
      ->condition('project_id.entity.group_id.entity.workspace_id', $workspace->id())
      ->exists('machine')
      ->execute();
    $by_name = [];
    foreach ($runners->loadMultiple($ids) as $runner) {
      assert($runner instanceof BbConductorInterface);
      $machine = $runner->getMachine();
      if ($machine instanceof BbMachineInterface) {
        $by_name[strtolower((string) $machine->get('host_key')->value)][(int) $machine->id()] = $machine;
      }
    }
    $unique = [];
    foreach ($by_name as $same) {
      if (count($same) === 1) {
        $unique += $same;
      }
    }
    return $unique;
  }

  /**
   * The key of a machine's waiting login in one network.
   */
  private function joinKey(BbWorkspaceInterface $workspace, BbMachineInterface $machine): string {
    return $workspace->id() . ':' . $machine->id();
  }

  /**
   * The expiring store of waiting logins.
   */
  private function joins(): KeyValueStoreExpirableInterface {
    return $this->keyValue->get('bb_core.vpn_join');
  }

}
