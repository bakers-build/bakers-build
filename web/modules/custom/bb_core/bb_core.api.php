<?php

/**
 * @file
 * Hooks provided by the bb_core module.
 */

declare(strict_types=1);

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbTeamInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the workspaces whose team projects an account reads in full.
 *
 * By default these are the workspaces where the account holds a see-all rank
 * (BbWorkspaceReadScope::SEE_ALL_WORKSPACE_ROLE_IDS). Only workspaces the
 * account is a member of take effect; others' private projects stay hidden.
 * Implementations must not run access-checked queries: the read scope is being
 * resolved.
 *
 * @param array<int> $workspace_ids
 *   The workspace ids, to add to or remove from.
 * @param int $uid
 *   The account being resolved.
 */
function hook_bb_workspace_read_scope_see_all_alter(array &$workspace_ids, int $uid): void {
  // A service account bound to workspace 42 reads all of it.
  if ($uid === 7) {
    $workspace_ids[] = 42;
  }
}

/**
 * Alters whether an account places a project in a team it is no member of.
 *
 * BbGroupScopeConstraint asks this only for a `bb_project` team the account
 * neither belongs to nor sees all of; the account still needs
 * `create bb_project` in the team's workspace afterwards.
 *
 * @param bool $allowed
 *   Whether the placement stands; FALSE by default.
 * @param \Drupal\bb_core\Entity\BbTeamInterface $team
 *   The team the project is placed in.
 * @param \Drupal\Core\Session\AccountInterface $account
 *   The acting account.
 */
function hook_bb_project_team_placement_alter(bool &$allowed, BbTeamInterface $team, AccountInterface $account): void {
  // Account 7 places projects in team 3.
  if ((int) $account->id() === 7 && (int) $team->id() === 3) {
    $allowed = TRUE;
  }
}

/**
 * @} End of "addtogroup hooks".
 */
