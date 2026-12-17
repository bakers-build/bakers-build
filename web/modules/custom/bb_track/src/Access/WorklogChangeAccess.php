<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_track\Entity\Worklog;

/**
 * A change row is readable where its worklog is; only the service writes.
 */
final class WorklogChangeAccess extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $worklog = $entity->get('worklog_id')->entity;
    if ($operation !== 'view' || !$worklog instanceof Worklog) {
      return AccessResult::forbidden()->addCacheableDependency($entity);
    }
    return $worklog->access('view', $account, TRUE)->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::forbidden();
  }

}
