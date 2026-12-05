<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer;

use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * Moves one kind of workspace-scoped data during a workspace transfer.
 *
 * Services tagged `bb_core.workspace_transfer_step` run in descending
 * `priority` inside one transaction. A step writes scope columns directly,
 * so no entity hook fires, and records what it wrote in the context.
 */
interface WorkspaceTransferStepInterface {

  /**
   * What this step would move, refuse and warn about; writes nothing.
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory;

  /**
   * Moves this step's data inside the running transaction.
   */
  public function apply(TransferContext $context): void;

}
