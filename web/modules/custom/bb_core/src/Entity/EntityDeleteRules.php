<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityLastInstalledSchemaRepositoryInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\og\GroupTypeManagerInterface;

/**
 * What deleting an entity blocks, deletes with it and detaches from others.
 *
 * Each rule names a referencing entity type and field. A rule whose field is
 * not installed on this site (an optional module) is skipped.
 */
final class EntityDeleteRules {

  /**
   * A referencing entity keeps the entity from being deleted.
   */
  public const string BLOCK = 'block';

  /**
   * A referencing entity is deleted with it.
   */
  public const string CASCADE = 'cascade';

  /**
   * The reference is removed from the referencing entity.
   */
  public const string DETACH = 'detach';

  /**
   * Blocks when the field holds only this entity, otherwise detaches.
   */
  private const string SOLE = 'sole';

  /**
   * Cascades the referencing entity with the lowest id; every other blocks.
   */
  private const string FIRST = 'first';

  /**
   * Rules per deleted entity type: [action, referencing type, field].
   */
  private const array RULES = [
    'bb_ticket' => [
      // Logged time keeps its ticket; submitted time cannot change at all.
      [self::BLOCK, 'bb_track_worklog', 'ticket_id'],
      [self::CASCADE, 'bb_comment', 'ticket_id'],
      [self::CASCADE, 'bb_run', 'ticket_id'],
      [self::CASCADE, 'bb_inbox_message', 'ticket_id'],
      [self::CASCADE, 'bb_activity', 'ticket_id'],
      [self::DETACH, 'bb_thread', 'ticket_id'],
      [self::DETACH, 'bb_ticket', 'parent_id'],
      [self::DETACH, 'bb_ticket', 'blocked_by'],
      [self::DETACH, 'bb_ticket', 'referenced_tickets'],
      [self::DETACH, 'bb_ticket_trigger', 'last_ticket_id'],
      [self::DETACH, 'bb_track_account', 'tickets'],
    ],
    'bb_project' => [
      [self::BLOCK, 'bb_ticket', 'project_id'],
      [self::BLOCK, 'bb_track_worklog', 'project_id'],
      // Worklogs block above, so no logged time goes with its account.
      [self::CASCADE, 'bb_track_account', 'project_id'],
      // After the accounts, whose milestone fees keep a milestone.
      [self::CASCADE, 'bb_milestone', 'project_id'],
      [self::CASCADE, 'bb_environment', 'project_id'],
      [self::CASCADE, 'bb_thread', 'project_id'],
      // A conductor serves one project; its own rules detach the rest.
      [self::CASCADE, 'bb_conductor', 'project_id'],
      // Their triggers follow through TicketTriggerHooks::entityDelete().
      [self::CASCADE, 'bb_ticket_template', 'project_id'],
      [self::CASCADE, 'bb_webhook', 'project_id'],
      [self::DETACH, 'bb_profile', 'favorite_projects'],
    ],
    'bb_thread' => [
      [self::CASCADE, 'bb_run', 'thread_id'],
    ],
    'bb_track_account' => [
      [self::BLOCK, 'bb_track_worklog', 'account_id'],
      // Sheets are never deleted, so their account stays too.
      [self::BLOCK, 'bb_track_billing_sheet', 'account_id'],
      [self::CASCADE, 'bb_track_milestone_fee', 'account_id'],
    ],
    'bb_team' => [
      [self::SOLE, 'bb_project', 'teams'],
      // The invitation still joins the workspace; WorkspaceInvite skips a
      // team that is gone.
      [self::DETACH, 'bb_invite', 'team_id'],
    ],
    'bb_group' => [
      [self::BLOCK, 'bb_project', 'group_id'],
      [self::CASCADE, 'bb_webhook', 'group_id'],
    ],
    'bb_environment' => [
      [self::DETACH, 'bb_ticket', 'environments'],
    ],
    'bb_milestone' => [
      [self::BLOCK, 'bb_track_milestone_fee', 'milestone_id'],
      [self::DETACH, 'bb_ticket', 'milestone_id'],
    ],
    'bb_comment' => [
      [self::DETACH, 'bb_activity', 'comment_id'],
      [self::DETACH, 'bb_comment', 'replaces'],
    ],
    'bb_term' => [
      [self::BLOCK, 'bb_ticket', 'ticket_type'],
      [self::BLOCK, 'bb_ticket', 'recipe'],
      [self::BLOCK, 'bb_ticket_template', 'ticket_type'],
      [self::BLOCK, 'bb_ticket_template', 'recipe'],
      [self::DETACH, 'bb_ticket', 'labels'],
      [self::DETACH, 'bb_ticket_template', 'labels'],
      // Ends a thread that still waits for its runner.
      [self::DETACH, 'bb_thread', 'labels'],
    ],
    'bb_conductor' => [
      [self::DETACH, 'bb_ticket', 'conductor_id'],
      [self::DETACH, 'bb_run', 'conductor_id'],
      // After the runs: it ends the thread, which ends its open run.
      [self::DETACH, 'bb_thread', 'conductor_id'],
      [self::DETACH, 'bb_ticket_template', 'conductor_id'],
      [self::DETACH, 'bb_inbox_message', 'conductor_id'],
      [self::DETACH, 'bb_activity', 'conductor_id'],
      [self::DETACH, 'bb_addon', 'conductors'],
    ],
    'bb_machine' => [
      [self::CASCADE, 'bb_conductor', 'machine'],
    ],
    // A project needs a group, so the group block covers projects too.
    'bb_workspace' => [
      [self::BLOCK, 'bb_group', 'workspace_id'],
      [self::BLOCK, 'user', 'bb_service_workspace'],
      // Cascades run in this order: templates go before the terms they use
      // as type or recipe, which would otherwise block.
      [self::CASCADE, 'bb_invite', 'workspace_id'],
      // The first team is the one provisioning created; any later one blocks.
      [self::FIRST, 'bb_team', 'workspace_id'],
      [self::CASCADE, 'bb_ticket_trigger', 'workspace_id'],
      [self::CASCADE, 'bb_webhook', 'workspace_id'],
      [self::CASCADE, 'bb_addon', 'workspace_id'],
      [self::CASCADE, 'bb_ticket_template', 'workspace_id'],
      [self::CASCADE, 'bb_term', 'workspace_id'],
      [self::CASCADE, 'bb_profile', 'workspace_id'],
    ],
  ];

  /**
   * The entities this service is deleting as a cascade, keyed type:id.
   *
   * @var array<string, true>
   */
  private array $cascading = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityLastInstalledSchemaRepositoryInterface $installedSchema,
    // Absent where og is not enabled, such as some kernel tests.
    private readonly ?GroupTypeManagerInterface $groupTypeManager = NULL,
  ) {}

  /**
   * The entities each action touches when the entity is deleted.
   *
   * @return array<string, list<\Drupal\Core\Entity\ContentEntityInterface>>
   *   Referencing entities keyed by BLOCK, CASCADE and DETACH.
   */
  public function references(EntityInterface $entity): array {
    $found = [self::BLOCK => [], self::CASCADE => [], self::DETACH => []];
    foreach ($this->matches($entity) as [$action, $referencing]) {
      $found[$action][] = $referencing;
    }
    foreach ($found as $action => $entities) {
      $unique = [];
      foreach ($entities as $item) {
        $unique[$item->getEntityTypeId() . ':' . $item->id()] = $item;
      }
      $found[$action] = array_values($unique);
    }
    return $found;
  }

  /**
   * Applies the rules before the entity is deleted.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   When an entity still blocks the delete.
   */
  public function apply(EntityInterface $entity): void {
    $matches = $this->matches($entity);
    $blockers = array_filter($matches, fn($match) => $match[0] === self::BLOCK);
    if ($blockers !== []) {
      throw new EntityStorageException(sprintf('%s %s is still referenced by %d entities.', $entity->getEntityTypeId(), $entity->id(), count($blockers)));
    }
    foreach ($matches as [$action, $referencing, $field]) {
      if ($action === self::DETACH) {
        $referencing->get($field)->filter(fn($item) => (string) $item->target_id !== (string) $entity->id());
        $referencing->save();
      }
    }
    foreach ($matches as [$action, $referencing]) {
      if ($action === self::CASCADE) {
        $key = $referencing->getEntityTypeId() . ':' . $referencing->id();
        $this->cascading[$key] = TRUE;
        try {
          $referencing->delete();
        }
        finally {
          unset($this->cascading[$key]);
        }
      }
    }
    $this->deleteMemberships($entity);
  }

  /**
   * Deletes the memberships of a deleted OG group.
   *
   * OG leaves them behind while `delete_orphans` is off, as shipped.
   */
  private function deleteMemberships(EntityInterface $entity): void {
    if ($this->groupTypeManager?->isGroup($entity->getEntityTypeId(), $entity->bundle()) !== TRUE) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('og_membership');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('entity_type', $entity->getEntityTypeId())
      ->condition('entity_id', $entity->id())
      ->execute();
    if ($ids !== []) {
      $storage->delete($storage->loadMultiple($ids));
    }
  }

  /**
   * Whether the entity is being deleted along with an entity it belongs to.
   *
   * Lets a storage that refuses direct deletes accept this one.
   */
  public function isCascading(EntityInterface $entity): bool {
    return isset($this->cascading[$entity->getEntityTypeId() . ':' . $entity->id()]);
  }

  /**
   * Loads every referencing entity per rule.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being deleted.
   * @param list<array{0: string, 1: string, 2: string}>|null $rules
   *   The rules to apply; NULL for all of the entity type.
   *
   * @return list<array{0: string, 1: \Drupal\Core\Entity\ContentEntityInterface, 2: string}>
   *   One [action, referencing entity, field] per reference.
   */
  private function matches(EntityInterface $entity, ?array $rules = NULL): array {
    $matches = [];
    if ($entity->id() === NULL) {
      return [];
    }
    foreach ($rules ?? self::RULES[$entity->getEntityTypeId()] ?? [] as [$action, $type, $field]) {
      if (!$this->fieldExists($type, $field)) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($type);
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition($field, $entity->id())->execute();
      $first = $ids === [] ? NULL : min(array_map('intval', $ids));
      foreach ($storage->loadMultiple($ids) as $referencing) {
        assert($referencing instanceof ContentEntityInterface);
        if ($type === $entity->getEntityTypeId() && $referencing->id() === $entity->id()) {
          continue;
        }
        $resolved = match ($action) {
          self::SOLE => count($referencing->get($field)->getValue()) > 1 ? self::DETACH : self::BLOCK,
          self::FIRST => (int) $referencing->id() === $first ? self::CASCADE : self::BLOCK,
          default => $action,
        };
        $matches[] = [$resolved, $referencing, $field];
      }
    }
    return [...$matches, ...$this->cascadeBlockers($matches)];
  }

  /**
   * What blocks a cascaded entity also blocks this delete, before any change.
   *
   * A blocker that this delete cascades, itself or through another cascaded
   * entity, goes with it and does not block.
   *
   * @param list<array{0: string, 1: \Drupal\Core\Entity\ContentEntityInterface, 2: string}> $matches
   *   The entity's own matches.
   *
   * @return list<array{0: string, 1: \Drupal\Core\Entity\ContentEntityInterface, 2: string}>
   *   The cascaded entities' blockers.
   */
  private function cascadeBlockers(array $matches): array {
    $key = fn(EntityInterface $e): string => $e->getEntityTypeId() . ':' . $e->id();
    $cascaded = [];
    foreach ($matches as [$action, $referencing]) {
      if ($action === self::CASCADE) {
        $cascaded[$key($referencing)] = $referencing;
      }
    }
    $blockers = [];
    $gone = $cascaded;
    foreach ($cascaded as $referencing) {
      // Detach rules cannot block; skip loading what they would touch.
      $rules = array_values(array_filter(self::RULES[$referencing->getEntityTypeId()] ?? [], fn(array $rule) => $rule[0] !== self::DETACH));
      foreach ($this->matches($referencing, $rules) as $match) {
        if ($match[0] === self::BLOCK) {
          $blockers[] = $match;
        }
        elseif ($match[0] === self::CASCADE) {
          $gone[$key($match[1])] = $match[1];
        }
      }
    }
    return array_values(array_filter($blockers, static fn (array $match): bool => !isset($gone[$key($match[1])])));
  }

  /**
   * Whether the referencing field is installed; an absent table has no rows.
   */
  private function fieldExists(string $type, string $field): bool {
    return isset($this->installedSchema->getLastInstalledFieldStorageDefinitions($type)[$field]);
  }

}
