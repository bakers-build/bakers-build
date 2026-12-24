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
 * The machines of a private network, and who asks to join it.
 *
 * People are UUIDs. Which of the owner's machines an account gets:
 * MachineVisibilityInterface::syncMachineIds(). An attached workspace brings
 * every machine that may join, as no sync account has a team seat there.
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
    private readonly VpnSharing $sharing,
    private readonly KeyValueExpirableFactoryInterface $keyValue,
  ) {}

  /**
   * The machines of a workspace's network an account's sync gets, by ID.
   *
   * @return list<array{machine_id: string, uuid: string, viewers: list<string>, login_id: string|null, ssh_user: string}>
   *   Each machine with its viewers among the active members, as UUIDs, and
   *   the ID of its waiting login, and the local user SSH signs in as. An ID
   *   registered twice is left out.
   */
  public function machines(BbWorkspaceInterface $owner, AccountInterface $account): array {
    $members = $this->members->uuids($owner);
    $served = array_intersect_key($this->runnerMachines($owner), array_flip($this->visibility->syncMachineIds($account)));
    foreach ($this->sharing->attached($owner) as $workspace) {
      $own_members = $this->members->ofWorkspace($workspace);
      $served += array_filter($this->runnerMachines($workspace), fn (BbMachineInterface $machine): bool =>
        isset($own_members[(int) $machine->get('owner_user_id')->target_id]) && $this->visibility->mayJoinNetwork($machine));
    }
    $machines = [];
    foreach (array_intersect_key($this->unique($owner), $served) as $machine) {
      $login_id = $this->joins()->get($this->joinKey($owner, $machine));
      $machines[(string) $machine->get('host_key')->value] = [
        'machine_id' => (string) $machine->get('host_key')->value,
        'uuid' => (string) $machine->uuid(),
        'viewers' => array_values(array_intersect_key($members, array_flip($this->visibility->viewerIds($machine)))),
        'login_id' => is_string($login_id) ? $login_id : NULL,
        'ssh_user' => $machine->getSshUser(),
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
   *   network, or the login waits for another machine: whoever gets that
   *   machine can read its login ID.
   */
  public function requestJoin(BbWorkspaceInterface $workspace, BbMachineInterface $machine, string $login_id): void {
    if (!$this->visibility->mayJoinNetwork($machine)) {
      throw new \DomainException("The owner of this machine did not put it into the private network; they tick 'Private network' in the machine's Settings.");
    }
    $owner = $this->sharing->owner($workspace);
    if (!isset($this->unique($owner)[(int) $machine->id()])) {
      throw new \DomainException('The machine ID of this runner is registered more than once in the private network; give one machine another ID.');
    }
    $key = $this->joinKey($owner, $machine);
    if (in_array($login_id, array_diff_key($this->joins()->getAll(), [$key => TRUE]), TRUE)) {
      throw new \DomainException('This login waits for another machine.');
    }
    $this->joins()->setWithExpire($key, $login_id, self::JOIN_TTL);
  }

  /**
   * The network's machines with a runner whose ID no other one has.
   *
   * Owners register IDs independently, and node names ignore case, so a
   * duplicate could open another owner's machine.
   *
   * @return array<int, \Drupal\bb_core\Entity\BbMachineInterface>
   *   Machines by entity id.
   */
  private function unique(BbWorkspaceInterface $owner): array {
    $by_name = [];
    foreach ([$owner, ...$this->sharing->attached($owner)] as $workspace) {
      foreach ($this->runnerMachines($workspace) as $id => $machine) {
        $by_name[strtolower((string) $machine->get('host_key')->value)][$id] = $machine;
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
   * The machines with a runner in one workspace.
   *
   * @return array<int, \Drupal\bb_core\Entity\BbMachineInterface>
   *   Machines by entity id.
   */
  private function runnerMachines(BbWorkspaceInterface $workspace): array {
    $runners = $this->entityTypeManager->getStorage('bb_conductor');
    $ids = $runners->getQuery()
      ->accessCheck(FALSE)
      ->condition('project_id.entity.group_id.entity.workspace_id', $workspace->id())
      ->exists('machine')
      ->execute();
    $machines = [];
    foreach ($runners->loadMultiple($ids) as $runner) {
      assert($runner instanceof BbConductorInterface);
      $machine = $runner->getMachine();
      if ($machine instanceof BbMachineInterface) {
        $machines[(int) $machine->id()] = $machine;
      }
    }
    return $machines;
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
