<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * Keeps a member's target profile, otherwise moves the source profile.
 *
 * Runs before the member step: adding a membership provides a profile, and
 * a moved one must already be in place then.
 */
final class ProfileStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $moving = array_diff_key($this->profiles((int) $source->id()), $this->profiles((int) $target->id()));
    return (new TransferInventory())->count((string) $this->t('Profiles'), count($moving));
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $source = $this->profiles((int) $context->source->id());
    $target = $this->profiles((int) $context->target->id());
    $moving = array_diff_key($source, $target);
    if ($moving !== []) {
      $this->database->update('bb_profile')
        ->fields(['workspace_id' => $context->target->id()])
        ->condition('id', array_values($moving), 'IN')
        ->execute();
      $context->touch('bb_profile', $moving);
    }
    $dropped = array_values(array_intersect_key($source, $target));
    if ($dropped !== []) {
      $storage = $this->entityTypeManager->getStorage('bb_profile');
      $storage->delete($storage->loadMultiple($dropped));
    }
  }

  /**
   * Profile ids of a workspace, keyed by account.
   *
   * @return array<int, int>
   *   The ids.
   */
  private function profiles(int $workspaceId): array {
    return array_map('intval', $this->database->select('bb_profile', 'p')
      ->fields('p', ['uid', 'id'])
      ->condition('workspace_id', $workspaceId)
      ->execute()
      ->fetchAllKeyed());
  }

}
