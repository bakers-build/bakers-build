<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbMilestone;

/**
 * A milestone is viewed with its project and written with its update access.
 */
final class BbMilestoneAccess extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof BbMilestone);
    return $this->projectAccess($entity, $operation === 'view' ? 'view' : 'update', $account);
  }

  /**
   * {@inheritdoc}
   *
   * No project is known here; the new row's field access is the real gate.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIf($account->isAuthenticated())->addCacheContexts(['user.roles:anonymous']);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $milestone = $items?->getEntity();
    if ($operation !== 'edit' || !$milestone instanceof BbMilestone) {
      return parent::checkFieldAccess($operation, $field_definition, $account, $items);
    }
    if ($field_definition->getName() === 'project_id' && !$milestone->isNew()) {
      return AccessResult::forbidden('A milestone stays in its project.');
    }
    return $this->projectAccess($milestone, 'update', $account);
  }

  /**
   * The project's own answer, cacheable on both.
   */
  private function projectAccess(BbMilestone $milestone, string $operation, AccountInterface $account): AccessResultInterface {
    $project = $milestone->getProject();
    if ($project === NULL) {
      return AccessResult::forbidden('A milestone needs an existing project.')->addCacheableDependency($milestone);
    }
    $access = $project->access($operation, $account, TRUE);
    return AccessResult::allowedIf($access->isAllowed())
      ->addCacheableDependency($access)->addCacheableDependency($project)->addCacheableDependency($milestone)->cachePerUser();
  }

}
