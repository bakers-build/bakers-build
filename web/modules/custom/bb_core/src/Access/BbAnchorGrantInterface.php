<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * An access handler granting an anchor that no rank permission covers.
 *
 * BbGroupScopeConstraintValidator asks it only after
 * BbRankEntityFence::mayCreateIn() refused, so a grant can only widen the
 * create fence for the rows its handler vouches for.
 */
interface BbAnchorGrantInterface {

  /**
   * Whether the account may anchor this row by the target.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The row being validated.
   * @param string $field
   *   The anchor field name.
   * @param \Drupal\Core\Entity\EntityInterface $target
   *   The referenced entity.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The acting account.
   */
  public function grantsAnchor(EntityInterface $entity, string $field, EntityInterface $target, AccountInterface $account): bool;

}
