<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * Who may transfer a workspace into another one: its owner, who may delete it.
 *
 * Owner only, site administrators included: a transfer also needs ownership
 * of the target, which a site role does not grant.
 */
final class WorkspaceTransferAccess {

  /**
   * Route access for `entity.bb_workspace.transfer_form`.
   */
  public static function access(BbWorkspaceInterface $bb_workspace, AccountInterface $account): AccessResultInterface {
    $owner = (int) $account->id() !== 0 && (int) $bb_workspace->get('owner_user_id')->target_id === (int) $account->id();
    return AccessResult::allowedIf($owner)
      ->andIf($bb_workspace->access('delete', $account, TRUE))
      ->cachePerUser()
      ->addCacheableDependency($bb_workspace);
  }

}
