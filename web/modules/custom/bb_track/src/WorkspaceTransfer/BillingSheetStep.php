<?php

declare(strict_types=1);

namespace Drupal\bb_track\WorkspaceTransfer;

use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\ScopeColumnStep;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;

/**
 * Moves the billing sheets with their numbers unchanged.
 *
 * Issued documents carry the number, so a number the target already uses is
 * kept and named in a warning.
 */
final class BillingSheetStep extends ScopeColumnStep {

  /**
   * {@inheritdoc}
   */
  protected function entityTypeId(): string {
    return 'bb_track_billing_sheet';
  }

  /**
   * {@inheritdoc}
   */
  protected function kind(): string {
    return (string) $this->t('Billing sheets');
  }

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $inventory = parent::inventory($source, $target);
    $taken = $this->names((int) $target->id(), 'number');
    foreach (array_intersect($this->names((int) $source->id(), 'number'), $taken) as $number) {
      $inventory->warn($this->t('The billing sheet number %number exists in both workspaces.', ['%number' => $number]));
    }
    return $inventory;
  }

}
