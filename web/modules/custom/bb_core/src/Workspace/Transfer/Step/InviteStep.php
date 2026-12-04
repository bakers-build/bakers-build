<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\ScopeColumnStep;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;

/**
 * Moves open invitations; one the target already covers is dropped.
 *
 * Covered means the target has an invitation or a member with that address.
 */
final class InviteStep extends ScopeColumnStep {

  /**
   * {@inheritdoc}
   */
  protected function entityTypeId(): string {
    return 'bb_invite';
  }

  /**
   * {@inheritdoc}
   */
  protected function kind(): string {
    return (string) $this->t('Invitations');
  }

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    return (new TransferInventory())->count($this->kind(), count($this->ids((int) $source->id())) - count($this->covered($source, $target)));
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $covered = $this->covered($context->source, $context->target);
    if ($covered !== []) {
      $this->database->delete('bb_invite')->condition('id', $covered, 'IN')->execute();
      $context->touch('bb_invite', $covered);
    }
    parent::apply($context);
  }

  /**
   * Source invitations whose address the target already covers.
   *
   * @return list<int>
   *   The ids.
   */
  private function covered(BbWorkspaceInterface $source, BbWorkspaceInterface $target): array {
    $taken = array_map('mb_strtolower', $this->names((int) $target->id(), 'email'));
    $query = $this->database->select('og_membership', 'm');
    $query->join('users_field_data', 'u', '[u].[uid] = [m].[uid]');
    $members = $query->fields('u', ['mail'])
      ->condition('m.entity_type', 'bb_workspace')
      ->condition('m.entity_id', (string) $target->id())
      ->isNotNull('u.mail')
      ->execute()
      ->fetchCol();
    $taken = [...$taken, ...array_map('mb_strtolower', $members)];
    $covered = [];
    foreach ($this->names((int) $source->id(), 'email') as $id => $email) {
      if (in_array(mb_strtolower((string) $email), $taken, TRUE)) {
        $covered[] = (int) $id;
      }
    }
    return $covered;
  }

}
