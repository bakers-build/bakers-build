<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\user\EntityOwnerInterface;

/**
 * Lifts the parent handler's limit of `view` to published rows.
 *
 * Unpublished means disabled for these types, not hidden. For a type without a
 * published key the result is the parent's.
 */
trait UnpublishedStaysVisibleTrait {

  /**
   * {@inheritdoc}
   */
  public function buildConditions($operation, AccountInterface $account) {
    $admin = $this->entityType->getAdminPermission();
    if ($operation !== 'view' || (is_string($admin) && $account->hasPermission($admin))) {
      return parent::buildConditions($operation, $account);
    }
    $conditions = $this->entityType->entityClassImplements(EntityOwnerInterface::class)
      ? $this->buildEntityOwnerConditions($operation, $account)
      : $this->buildEntityConditions($operation, $account);
    if ($conditions === NULL) {
      $conditions = new ConditionGroup('OR');
      $conditions->addCacheContexts(['user.permissions']);
      $conditions->alwaysFalse();
    }
    return $conditions;
  }

}
