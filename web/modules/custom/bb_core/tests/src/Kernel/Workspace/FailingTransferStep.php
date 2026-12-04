<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Workspace;

use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * A last transfer step that fails after every other step has written.
 */
final class FailingTransferStep implements WorkspaceTransferStepInterface {

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    return new TransferInventory();
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    throw new \RuntimeException('The last step failed.');
  }

}
