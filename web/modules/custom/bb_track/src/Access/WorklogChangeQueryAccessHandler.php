<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Session\AccountInterface;
use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\entity\QueryAccess\QueryAccessHandlerBase;

/**
 * Access-checked queries find no change rows; readers go through the worklog.
 *
 * Milestone fees use it too: readers go through the account.
 */
final class WorklogChangeQueryAccessHandler extends QueryAccessHandlerBase {

  /**
   * {@inheritdoc}
   */
  public function buildConditions($operation, AccountInterface $account): ConditionGroup {
    return (new ConditionGroup('AND'))->alwaysFalse();
  }

}
