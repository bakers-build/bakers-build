<?php

/**
 * @file
 * Hooks provided by the bb_core module.
 */

declare(strict_types=1);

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
 * @} End of "addtogroup hooks".
 */
