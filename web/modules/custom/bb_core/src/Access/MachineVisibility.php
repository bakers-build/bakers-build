<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;

/**
 * Machine visibility from ownership and bot team seats.
 *
 * A developer is an active human with a team seat that is not Reporter-only
 * and a Contributor or Admin rank in the team's workspace.
 */
final class MachineVisibility implements MachineVisibilityInterface {

  /**
   * Workspace ranks that make a team seat a developer seat.
   */
  private const DEVELOPER_RANKS = ['bb_workspace-bb_workspace-contributor', 'bb_workspace-bb_workspace-lead'];

  /**
   * Viewer ids by machine owner id.
   *
   * @var array<int, list<int>>
   */
  private array $viewers = [];

  /**
   * Visible machine ids by account id.
   *
   * @var array<int, list<int>>
   */
  private array $machines = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly BbRankCapabilityInterface $capability,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function viewerIds(BbMachineInterface $machine): array {
    $owner = (int) $machine->get('owner_user_id')->target_id;
    if ($owner === 0) {
      return [];
    }
    if (!isset($this->viewers[$owner])) {
      $ids = [$owner];
      if ($this->isBot($owner)) {
        foreach ($this->teamSeats('uid', $owner) as $bot_seat) {
          foreach ($this->teamSeats('entity_id', $bot_seat->getGroupId()) as $seat) {
            if (!$this->isBot((int) $seat->getOwnerId()) && $this->hasDeveloperRights($seat)) {
              $ids[] = (int) $seat->getOwnerId();
            }
          }
        }
      }
      $this->viewers[$owner] = $this->sorted($ids);
    }
    return $this->viewers[$owner];
  }

  /**
   * {@inheritdoc}
   */
  public function machineIds(AccountInterface $account): array {
    $uid = (int) $account->id();
    if ($uid === 0) {
      return [];
    }
    return $this->machines[$uid] ??= $this->ownedBy($this->isBot($uid) ? [$uid] : [$uid, ...$this->teamBots($uid)]);
  }

  /**
   * {@inheritdoc}
   */
  public function teamMachineIds(int $team_id): array {
    $holders = array_map(static fn (OgMembershipInterface $seat): int => (int) $seat->getOwnerId(), $this->teamSeats('entity_id', $team_id));
    $bots = array_values(array_filter($holders, $this->isBot(...)));
    return $bots === [] ? [] : $this->ownedBy($bots);
  }

  /**
   * {@inheritdoc}
   */
  public function syncMachineIds(AccountInterface $account): array {
    $uid = (int) $account->id();
    if ($uid === 0) {
      return [];
    }
    $ids = $this->ownedBy([$uid, ...($this->isBot($uid) ? $this->teammates($uid) : $this->teamBots($uid))]);
    $machines = array_filter(
      $this->entityTypeManager->getStorage('bb_machine')->loadMultiple($ids),
      fn ($machine): bool => $machine instanceof BbMachineInterface && $this->mayJoinNetwork($machine),
    );
    return $this->sorted(array_keys($machines));
  }

  /**
   * {@inheritdoc}
   */
  public function mayJoinNetwork(BbMachineInterface $machine): bool {
    return $this->isBot((int) $machine->get('owner_user_id')->target_id) || (bool) $machine->get('vpn_opt_in')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function maySetSshUser(BbMachineInterface $machine, AccountInterface $account): bool {
    $owner = (int) $machine->get('owner_user_id')->target_id;
    if ($owner === 0 || (int) $account->id() === 0) {
      return FALSE;
    }
    if (!$this->isBot($owner)) {
      return $owner === (int) $account->id();
    }
    $workspace = $this->user($owner)?->get('bb_service_workspace')->entity;
    return $owner !== (int) $account->id()
      && $workspace instanceof EntityInterface
      && $this->capability->hasGroupRolePermission($account, 'update any bb_workspace', $workspace);
  }

  /**
   * {@inheritdoc}
   */
  public function canView(BbMachineInterface $machine, AccountInterface $account): bool {
    return (int) $account->id() !== 0 && in_array((int) $account->id(), $this->viewerIds($machine), TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->viewers = [];
    $this->machines = [];
  }

  /**
   * Everyone with a seat in the teams where a user has a developer's rights.
   *
   * @return list<int>
   *   The user ids, unsorted and possibly repeated.
   */
  private function teammates(int $uid): array {
    $ids = [];
    foreach ($this->teamSeats('uid', $uid) as $seat) {
      if (!$this->hasDeveloperRights($seat)) {
        continue;
      }
      foreach ($this->teamSeats('entity_id', $seat->getGroupId()) as $other) {
        $ids[] = (int) $other->getOwnerId();
      }
    }
    return $ids;
  }

  /**
   * The bots among a user's teammates.
   *
   * @return list<int>
   *   The user ids, unsorted and possibly repeated.
   */
  private function teamBots(int $uid): array {
    return array_values(array_filter($this->teammates($uid), $this->isBot(...)));
  }

  /**
   * The ids of the machines these users own, ascending.
   *
   * @param list<int> $owners
   *   The user ids.
   *
   * @return list<int>
   *   The machine ids.
   */
  private function ownedBy(array $owners): array {
    return $this->sorted($this->entityTypeManager->getStorage('bb_machine')->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner_user_id', array_unique($owners), 'IN')
      ->execute());
  }

  /**
   * Active team memberships matching one field.
   *
   * @return array<\Drupal\og\OgMembershipInterface>
   *   The memberships.
   */
  private function teamSeats(string $field, int|string $value): array {
    $storage = $this->entityTypeManager->getStorage('og_membership');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', 'bb_team')
      // entity_id is a string base field on og_membership.
      ->condition($field, (string) $value)
      ->condition('state', OgMembershipInterface::STATE_ACTIVE)
      ->execute();
    return $ids ? array_filter($storage->loadMultiple($ids), static fn ($seat): bool => $seat instanceof OgMembershipInterface) : [];
  }

  /**
   * Whether a team seat carries a developer's rights, human or bot.
   *
   * Its holder is active, not Reporter-only in the team, and a Contributor or
   * Admin of the team's workspace.
   */
  private function hasDeveloperRights(OgMembershipInterface $seat): bool {
    $user = $this->user((int) $seat->getOwnerId());
    if ($user === NULL || !$user->isActive()) {
      return FALSE;
    }
    $roles = $seat->getRolesIds();
    $reporter_only = in_array('bb_team-bb_team-reporter', $roles, TRUE)
      && !array_intersect(['bb_team-bb_team-lead', 'bb_team-bb_team-owner'], $roles);
    if ($reporter_only) {
      return FALSE;
    }
    $team = $this->entityTypeManager->getStorage('bb_team')->load($seat->getGroupId());
    $workspace = $team instanceof FieldableEntityInterface ? $team->get('workspace_id')->target_id : NULL;
    if ($workspace === NULL) {
      return FALSE;
    }
    return (bool) $this->entityTypeManager->getStorage('og_membership')->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', 'bb_workspace')
      ->condition('entity_id', (string) $workspace)
      ->condition('uid', $user->id())
      ->condition('state', OgMembershipInterface::STATE_ACTIVE)
      ->condition('roles', self::DEVELOPER_RANKS, 'IN')
      ->count()
      ->execute();
  }

  /**
   * Whether a user is a service account.
   *
   * The marker is read by name: bb_api_key declares it and depends on bb_core.
   */
  private function isBot(int $uid): bool {
    $user = $this->user($uid);
    return $user !== NULL && $user->hasField('bb_service_workspace') && !$user->get('bb_service_workspace')->isEmpty();
  }

  /**
   * Loads a user.
   */
  private function user(int $uid): ?UserInterface {
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Casts, de-duplicates and sorts ids.
   *
   * @param iterable<mixed> $ids
   *   The raw ids.
   *
   * @return list<int>
   *   The ids, ascending.
   */
  private function sorted(iterable $ids): array {
    $ints = [];
    foreach ($ids as $id) {
      $ints[(int) $id] = (int) $id;
    }
    sort($ints);
    return $ints;
  }

}
