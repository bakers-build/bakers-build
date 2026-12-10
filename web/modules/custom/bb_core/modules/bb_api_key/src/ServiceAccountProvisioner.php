<?php

declare(strict_types=1);

namespace Drupal\bb_api_key;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Members\MemberItemBuilder;
use Drupal\bb_core\Members\MembershipWriter;
use Drupal\og\OgMembershipInterface;
use Drupal\user\UserInterface;

/**
 * Who may manage which service accounts: the one rule every path asks.
 *
 * A workspace administrator manages every service account of the
 * workspace. A service account carrying the admin-set provisioner flag
 * manages only the bots it created, in any team of the workspace it is bound
 * to, reads and updates that workspace's team projects, and places projects
 * in the teams it owns or adopted (::placesInTeam()). It manages the webhooks
 * of the groups it owns or a workspace lead granted it
 * (::managesGroupWebhooks()). The flag and
 * the creator are immutable (`ServiceAccountHooks::userPresave()`), and
 * `ServiceAccountManager::create()` lets only an administrator set the flag,
 * so a bot never provisions further bots.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
final class ServiceAccountProvisioner {

  /**
   * The admin-set flag letting a service account provision its own bots.
   */
  public const string PROVISIONER_FIELD = 'bb_service_provisioner';

  /**
   * The account that created this service account.
   */
  public const string CREATOR_FIELD = 'bb_service_creator';

  /**
   * The provisioners a workspace lead lets manage a group's webhooks.
   */
  public const string WEBHOOK_GRANT_FIELD = 'webhook_provisioners';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MembershipWriter $membershipWriter,
    private readonly Connection $database,
  ) {}

  /**
   * Whether this service account carries the provisioner flag.
   */
  public function isProvisioner(UserInterface $user): bool {
    return !$user->get(ServiceAccountManager::MARKER_FIELD)->isEmpty() && (bool) $user->get(self::PROVISIONER_FIELD)->value;
  }

  /**
   * The uid of the account that created this service account, or NULL.
   */
  public function creatorId(UserInterface $user): ?int {
    $field = $user->get(self::CREATOR_FIELD);
    return $field->isEmpty() ? NULL : (int) $field->target_id;
  }

  /**
   * Whether the actor may manage service accounts of this workspace.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace the service account is (to be) bound to.
   * @param \Drupal\Core\Session\AccountInterface $actor
   *   The acting account.
   * @param \Drupal\user\UserInterface|null $bot
   *   The managed service account, or NULL when creating one.
   * @param \Drupal\bb_core\Entity\BbTeamInterface|null $team
   *   The team written to, or NULL when no team is involved.
   */
  public function mayManage(BbWorkspaceInterface $workspace, AccountInterface $actor, ?UserInterface $bot = NULL, ?BbTeamInterface $team = NULL): bool {
    if ($workspace->access('update', $actor)) {
      return TRUE;
    }
    $user = $this->activeProvisioner($actor);
    if ($user === NULL || $this->boundWorkspaceId($user) !== (int) $workspace->id()) {
      return FALSE;
    }
    if ($bot !== NULL && $this->creatorId($bot) !== (int) $user->id()) {
      return FALSE;
    }
    return $team === NULL || $this->inBoundWorkspace($user, $team);
  }

  /**
   * Whether the actor is an active provisioner managing this group's webhooks.
   *
   * It does when it owns the group or a workspace lead listed it in
   * ::WEBHOOK_GRANT_FIELD, and the group lies in its bound workspace, the same
   * rule ::mayManage() applies to teams.
   */
  public function managesGroupWebhooks(AccountInterface $actor, BbGroupInterface $group): bool {
    $user = $this->activeProvisioner($actor);
    if ($user === NULL || !$this->inBoundWorkspace($user, $group)) {
      return FALSE;
    }
    $uids = array_map('intval', array_column($group->get(self::WEBHOOK_GRANT_FIELD)->getValue(), 'target_id'));
    $uids[] = (int) $group->get('owner_user_id')->target_id;
    return in_array((int) $user->id(), $uids, TRUE);
  }

  /**
   * Whether the actor is an active provisioner bound to this team's workspace.
   */
  public function managesTeam(AccountInterface $actor, BbTeamInterface $team): bool {
    $user = $this->activeProvisioner($actor);
    return $user !== NULL && $this->inBoundWorkspace($user, $team);
  }

  /**
   * Whether the actor is an active provisioner that owns or adopted the team.
   *
   * Adopted: the team lies in its bound workspace and holds an active
   * membership of a bot it created. Placing a project there gives it no rank
   * over the team's people.
   */
  public function placesInTeam(AccountInterface $actor, BbTeamInterface $team): bool {
    $user = $this->activeProvisioner($actor);
    if ($user === NULL || !$this->inBoundWorkspace($user, $team)) {
      return FALSE;
    }
    if ((int) $team->get('owner_user_id')->target_id === (int) $user->id()) {
      return TRUE;
    }
    $bots = array_keys($this->createdBy($user));
    return $bots !== [] && (bool) $this->entityTypeManager->getStorage('og_membership')->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_type', 'bb_team')
      ->condition('entity_id', $team->id())
      ->condition('uid', $bots, 'IN')
      ->condition('state', OgMembershipInterface::STATE_ACTIVE)
      ->count()
      ->execute();
  }

  /**
   * The workspace an active provisioner is bound to, or NULL for others.
   */
  public function boundWorkspaceIdOf(AccountInterface $actor): ?int {
    $user = $this->activeProvisioner($actor);
    return $user === NULL ? NULL : $this->boundWorkspaceId($user);
  }

  /**
   * The groups whose webhooks an active provisioner manages.
   *
   * @return array<int>
   *   Ids of the groups of its bound workspace it owns or was granted; empty
   *   for any other account.
   */
  public function webhookGroupIds(AccountInterface $actor): array {
    $user = $this->activeProvisioner($actor);
    if ($user === NULL) {
      return [];
    }
    $query = $this->entityTypeManager->getStorage('bb_group')->getQuery()->accessCheck(FALSE);
    $ids = $query
      ->condition('workspace_id', $this->boundWorkspaceId($user))
      ->condition($query->orConditionGroup()
        ->condition('owner_user_id', $user->id())
        ->condition(self::WEBHOOK_GRANT_FIELD, $user->id()))
      ->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * The groups and teams a service account owns in its bound workspace.
   *
   * @return array<\Drupal\Core\Entity\ContentEntityInterface>
   *   Groups first, then teams.
   */
  public function ownedBy(UserInterface $user): array {
    $owned = [];
    foreach (['bb_group', 'bb_team'] as $type) {
      $storage = $this->entityTypeManager->getStorage($type);
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('owner_user_id', $user->id())
        ->condition('workspace_id', $this->boundWorkspaceId($user))
        ->sort('id')
        ->execute();
      array_push($owned, ...array_values($storage->loadMultiple($ids)));
    }
    return array_filter($owned, static fn ($entity): bool => $entity instanceof ContentEntityInterface);
  }

  /**
   * Hands groups and teams a provisioner owns to another one, as a lead.
   *
   * Only `owner_user_id` moves, so every ownership right moves with it;
   * memberships stay. The predecessor may be disabled already.
   *
   * @param \Drupal\user\UserInterface $from
   *   The provisioner owning the items.
   * @param \Drupal\user\UserInterface $to
   *   An active provisioner of the same workspace.
   * @param array<\Drupal\Core\Entity\ContentEntityInterface> $items
   *   Groups and teams $from owns; empty for all of them.
   * @param \Drupal\Core\Session\AccountInterface $actor
   *   A lead of the workspace.
   *
   * @return array<\Drupal\Core\Entity\ContentEntityInterface>
   *   The items handed over.
   *
   * @throws \InvalidArgumentException
   *   When the actor, the target or any item does not qualify; nothing moves.
   */
  public function handOver(UserInterface $from, UserInterface $to, array $items, AccountInterface $actor): array {
    $this->assertHandOverParties($from, $to, $actor);
    $items = $items === [] ? $this->ownedBy($from) : $items;
    foreach ($items as $item) {
      if (!in_array($item->getEntityTypeId(), ['bb_group', 'bb_team'], TRUE) || !$this->ownsInBoundWorkspace($from, $item)) {
        throw new \InvalidArgumentException("'{$item->label()}' is not a group or team the provisioner owns in its workspace.");
      }
    }
    $transaction = $this->database->startTransaction();
    try {
      foreach ($items as $item) {
        $item->set('owner_user_id', $to->id())->save();
      }
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
    return $items;
  }

  /**
   * Refuses a hand-over by a non-lead, or to anyone but a fellow provisioner.
   *
   * @throws \InvalidArgumentException
   */
  private function assertHandOverParties(UserInterface $from, UserInterface $to, AccountInterface $actor): void {
    $workspace = $from->get(ServiceAccountManager::MARKER_FIELD)->entity;
    if (!$workspace instanceof BbWorkspaceInterface || !$this->isProvisioner($from) || !$workspace->access('update', $actor)) {
      throw new \InvalidArgumentException('Only a workspace lead hands over what a provisioner of the workspace owns.');
    }
    if ((int) $to->id() === (int) $from->id() || !$to->isActive() || !$this->isProvisioner($to) || $this->boundWorkspaceId($to) !== (int) $workspace->id()) {
      throw new \InvalidArgumentException('The new owner must be another active provisioner of the same workspace.');
    }
  }

  /**
   * The actor's user as an active flagged service account, or NULL.
   */
  private function activeProvisioner(AccountInterface $actor): ?UserInterface {
    $user = $this->entityTypeManager->getStorage('user')->load($actor->id());
    return $user instanceof UserInterface && $user->isActive() && $this->isProvisioner($user) ? $user : NULL;
  }

  /**
   * Whether the service account owns a team or group of its bound workspace.
   */
  private function ownsInBoundWorkspace(UserInterface $user, ContentEntityInterface $entity): bool {
    return (int) $entity->get('owner_user_id')->target_id === (int) $user->id()
      && $this->inBoundWorkspace($user, $entity);
  }

  /**
   * Whether a team or group lies in the service account's bound workspace.
   */
  private function inBoundWorkspace(UserInterface $user, ContentEntityInterface $entity): bool {
    return (int) $entity->get('workspace_id')->target_id === $this->boundWorkspaceId($user);
  }

  /**
   * The workspace a service account is bound to.
   */
  private function boundWorkspaceId(UserInterface $user): int {
    return (int) $user->get(ServiceAccountManager::MARKER_FIELD)->target_id;
  }

  /**
   * Adds a service account to a team at Member or Reporter, or re-ranks it.
   *
   * `ServiceAccountHooks::ogMembershipPresave()` enforces the same rule for
   * every other write path.
   *
   * @throws \InvalidArgumentException
   *   When the role is not member/reporter, or the actor may not manage this
   *   service account in this team.
   */
  public function addToTeam(BbTeamInterface $team, UserInterface $user, string $teamRoleId, AccountInterface $actor): void {
    if (!in_array($teamRoleId, ServiceAccountManager::TEAM_ROLE_IDS, TRUE)) {
      throw new \InvalidArgumentException("'$teamRoleId' is not a team role a service account may hold.");
    }
    $workspace = $user->get(ServiceAccountManager::MARKER_FIELD)->entity;
    if (!$workspace instanceof BbWorkspaceInterface || !$this->mayManage($workspace, $actor, $user, $team)) {
      throw new \InvalidArgumentException('The acting account may not add this service account to this team.');
    }
    $this->grant($team, $user, $teamRoleId);
  }

  /**
   * Makes the account a member of the group with the given bare role name.
   *
   * Callers check who may do this; `ogMembershipPresave()` still enforces
   * the service-account allowlist on the write itself.
   *
   * @throws \InvalidArgumentException
   *   When the role is not configured on this site; writeRole() would
   *   silently skip it.
   */
  public function grant(ContentEntityInterface $group, UserInterface $user, string $roleId): void {
    $roles = MemberItemBuilder::assignableRoles($group);
    if (!isset($roles[$roleId])) {
      throw new \InvalidArgumentException('A service-account role is not configured on this site.');
    }
    if ($this->membershipWriter->membershipOf($group, (int) $user->id()) === NULL) {
      $this->membershipWriter->add($group, $user->id());
    }
    $this->membershipWriter->writeRole($group, (int) $user->id(), $roleId, $roles);
  }

  /**
   * The service accounts this account created, oldest first.
   *
   * @return array<int, \Drupal\user\UserInterface>
   *   The accounts, by uid.
   */
  public function createdBy(AccountInterface $creator): array {
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition(self::CREATOR_FIELD, $creator->id())
      ->condition(ServiceAccountManager::MARKER_FIELD, NULL, 'IS NOT NULL')
      ->sort('uid')
      ->execute();
    return array_filter($storage->loadMultiple($ids), fn ($user): bool => $user instanceof UserInterface);
  }

}
