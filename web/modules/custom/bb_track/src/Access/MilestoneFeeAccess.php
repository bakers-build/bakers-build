<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\MilestoneFee;

/**
 * A milestone fee is a price: account editors read it, AccountFees writes it.
 */
final class MilestoneFeeAccess extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $billing_account = $entity instanceof MilestoneFee ? $entity->get('account_id')->entity : NULL;
    if ($operation !== 'view' || !$billing_account instanceof Account) {
      return AccessResult::forbidden()->addCacheableDependency($entity);
    }
    // The account's own price field decides, archived accounts included.
    return $billing_account->get('fixed_fee')->access('view', $account, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::forbidden();
  }

}
