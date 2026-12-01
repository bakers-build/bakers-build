<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Access\BbGroupScopedAccount;
use Drupal\bb_core\Access\BbRankCapabilityInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * Billing sheets: who manages them, and (later) how they are made and billed.
 */
final class BillingSheets {

  /**
   * Constructs the billing sheet service.
   */
  public function __construct(
    private readonly BbRankCapabilityInterface $capability,
    private readonly bool $superUserEnabled,
  ) {
  }

  /**
   * Whether the user manages billing sheets of the workspace.
   *
   * The check of the Insights billing report route: the workspace overview
   * permission, answered inside that workspace only.
   */
  public function mayManage(AccountInterface $user, BbWorkspaceInterface $workspace): bool {
    // Drupal's uid-1 policy is a site-wide grant the scoped account omits.
    $scoped = $this->superUserEnabled && (int) $user->id() === 1
      ? $user
      : new BbGroupScopedAccount($user, [$workspace], $this->capability);
    return $scoped->hasPermission('view bakers figure workspace_overview');
  }

}
