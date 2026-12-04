<?php

declare(strict_types=1);

namespace Drupal\bb_webhook\WorkspaceTransfer;

use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\ScopeColumnStep;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;

/**
 * Moves the webhooks; a workspace-wide one arrives disabled.
 *
 * A webhook without project or group receives every event of its workspace,
 * so in the target it would receive the target's events too.
 */
final class WebhookStep extends ScopeColumnStep {

  /**
   * {@inheritdoc}
   */
  protected function entityTypeId(): string {
    return 'bb_webhook';
  }

  /**
   * {@inheritdoc}
   */
  protected function kind(): string {
    return (string) $this->t('Webhooks');
  }

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $inventory = parent::inventory($source, $target);
    foreach ($this->workspaceWide((int) $source->id()) as $name) {
      $inventory->warn($this->t('The workspace-wide webhook %name arrives disabled; enable it again if it should receive the target workspace’s events.', ['%name' => $name]));
    }
    return $inventory;
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $wide = array_keys($this->workspaceWide((int) $context->source->id()));
    if ($wide !== []) {
      $this->database->update('bb_webhook')->fields(['enabled' => 0])->condition('id', $wide, 'IN')->execute();
    }
    parent::apply($context);
  }

  /**
   * Names keyed by id of the enabled webhooks without project or group.
   *
   * @return array<int, string>
   *   The names.
   */
  private function workspaceWide(int $workspaceId): array {
    return $this->database->select('bb_webhook', 'w')
      ->fields('w', ['id', 'name'])
      ->condition('workspace_id', $workspaceId)
      ->condition('enabled', 1)
      ->isNull('project_id')
      ->isNull('group_id')
      ->execute()
      ->fetchAllKeyed();
  }

}
