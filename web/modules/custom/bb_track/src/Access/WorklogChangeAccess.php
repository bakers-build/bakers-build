<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Entity\WorklogChange;

/**
 * A change row is readable where its worklog is; only the service writes.
 */
final class WorklogChangeAccess extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $worklog = $entity instanceof WorklogChange ? $entity->get('worklog_id')->entity : NULL;
    if ($operation !== 'view' || !$worklog instanceof Worklog) {
      return AccessResult::forbidden()->addCacheableDependency($entity);
    }
    return AccessResult::neutral()->addCacheableDependency($entity)->orIf($worklog->access('view', $account, TRUE));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::forbidden();
  }

}
