<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\ScopeColumnStep;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;

/**
 * Moves the teams with their memberships and project links.
 *
 * Memberships and `bb_project__teams` reference the team, not the
 * workspace, so they need no write.
 */
final class TeamStep extends ScopeColumnStep {

  /**
   * {@inheritdoc}
   */
  protected function entityTypeId(): string {
    return 'bb_team';
  }

  /**
   * {@inheritdoc}
   */
  protected function kind(): string {
    return (string) $this->t('Teams');
  }

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $inventory = parent::inventory($source, $target);
    $taken = array_map('mb_strtolower', $this->names((int) $target->id()));
    foreach ($this->names((int) $source->id()) as $name) {
      if (in_array(mb_strtolower($name), $taken, TRUE)) {
        $inventory->warn($this->t('The target already has a team named %name; both teams keep the name.', ['%name' => $name]));
      }
    }
    return $inventory;
  }

}
