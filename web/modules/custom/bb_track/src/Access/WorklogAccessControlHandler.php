<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\BbWorkspaceReadScopeInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\WorklogScope;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Owner and team-lead access for Worklog.
 *
 * A team lead reads a member's entry and updates it while it is recorded and
 * unbilled; delete and the project stay the owner's.
 */
final class WorklogAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Fields a team lead may edit on a member's entry.
   */
  private const LEAD_FIELDS = ['work_date', 'duration_seconds', 'description', 'ticket_id', 'account_id'];

  /**
   * Constructs the handler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\bb_core\Access\BbWorkspaceReadScopeInterface $readScope
   *   Workspace membership resolver.
   * @param \Drupal\bb_track\WorklogScope $scope
   *   Team-lead read policy.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly BbWorkspaceReadScopeInterface $readScope,
    protected readonly WorklogScope $scope,
  ) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('entity_type.manager'),
      $container->get('bb_core.workspace_read_scope'),
      $container->get('bb_track.worklog_scope'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $denied = AccessResult::forbidden()
      ->addCacheContexts(['user'])
      ->addCacheableDependency($entity);

    if (!$entity instanceof Worklog || $account->isAnonymous()) {
      return $denied;
    }
    if ($operation === 'view') {
      $readable = !$entity->get('voided')->value && $this->scope->canView($entity, $account);
      return ($readable ? AccessResult::allowed() : AccessResult::forbidden())
        ->addCacheContexts(['user'])
        ->addCacheTags(['og_membership_list'])
        ->addCacheableDependency($entity);
    }
    if ($entity->get('voided')->value) {
      return $denied;
    }
    if ((int) $entity->getOwnerId() !== (int) $account->id()) {
      return $this->leadAccess($entity, $operation, $account, $denied);
    }

    $allowed = AccessResult::allowed()
      ->addCacheContexts(['user'])
      ->addCacheableDependency($entity);

    if (!in_array($operation, ['update', 'delete'], TRUE)) {
      return $denied;
    }
    if (!in_array((string) $entity->get('state')->value, ['recorded', 'proposed'], TRUE)) {
      return $denied;
    }
    return $this->recordingAccess($entity, $account, $allowed, $denied);
  }

  /**
   * A team lead updates a member's recorded entry; nobody else may write.
   */
  private function leadAccess(Worklog $entity, string $operation, AccountInterface $account, AccessResult $denied): AccessResultInterface {
    $denied->addCacheTags(['og_membership_list']);
    if ($operation !== 'update' || $entity->get('state')->value !== 'recorded' || !$this->scope->canView($entity, $account)) {
      return $denied;
    }
    $allowed = AccessResult::allowed()
      ->addCacheContexts(['user'])
      ->addCacheTags(['og_membership_list'])
      ->addCacheableDependency($entity);
    return $this->recordingAccess($entity, $account, $allowed, $denied);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    // Only BillingSheets writes sheet membership and billing status.
    if ($operation === 'edit' && in_array($field_definition->getName(), ['billing_sheet_id', 'billing_status'], TRUE)) {
      return AccessResult::forbidden();
    }
    // Someone else edits only these fields; the project stays the owner's.
    $entry = $items?->getEntity();
    if ($operation === 'edit' && !in_array($field_definition->getName(), self::LEAD_FIELDS, TRUE)
      && $entry instanceof Worklog && !$entry->isNew() && (int) $entry->getOwnerId() !== (int) $account->id()) {
      return AccessResult::forbidden()->addCacheContexts(['user'])->addCacheableDependency($entry);
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

  /**
   * Whether the worklog is billed; the results also depend on its sheet.
   */
  private function isBilled(Worklog $entity, AccessResult ...$results): bool {
    $sheet = $entity->get('billing_sheet_id')->entity;
    if ($sheet instanceof BillingSheet) {
      foreach ($results as $result) {
        $result->addCacheableDependency($sheet);
      }
    }
    return $entity->get('billing_status')->value === 'billed';
  }

  /**
   * Locks billed rows; retains project authority for editing recorded worklog.
   */
  private function recordingAccess(Worklog $entity, AccountInterface $account, AccessResult $allowed, AccessResult $denied): AccessResultInterface {
    if ($this->isBilled($entity, $allowed, $denied)) {
      return $denied;
    }
    $project = $entity->get('project_id')->entity;
    if (!$project instanceof BbProjectInterface) {
      return $allowed;
    }
    $rank = $denied
      ->addCacheContexts(['user.permissions'])
      ->addCacheTags(['og_membership_list']);
    if (!WorklogFormAccess::canRecordOnProject($account, $project)) {
      return $rank;
    }
    return $allowed
      ->addCacheContexts(['user.permissions'])
      ->addCacheTags(['og_membership_list']);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    $denied = AccessResult::forbidden()
      ->addCacheContexts(['user', 'user.permissions'])
      ->addCacheTags(['og_membership_list']);
    if ($account->isAnonymous()) {
      return $denied;
    }
    $workspace_ids = $this->readScope->workspaceIds($account);
    if ($workspace_ids === []) {
      return $denied;
    }
    foreach ($workspace_ids as $workspace_id) {
      $workspace = $this->entityTypeManager->getStorage('bb_workspace')->load($workspace_id);
      if ($workspace instanceof BbWorkspaceInterface
        && WorklogFormAccess::canRecord($account, $workspace)) {
        return AccessResult::allowed()
          ->addCacheContexts(['user', 'user.permissions'])
          ->addCacheTags(['og_membership_list']);
      }
    }
    return $denied;
  }

}
