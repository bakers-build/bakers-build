<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer;

use Drupal\Core\Database\Connection;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * Moves the rows of one entity type whose `workspace_id` is the source.
 *
 * The write goes straight to the base table, so no entity hook fires.
 */
abstract class ScopeColumnStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  public function __construct(
    protected readonly Connection $database,
  ) {}

  /**
   * The entity type, whose base table carries `workspace_id`.
   */
  abstract protected function entityTypeId(): string;

  /**
   * The kind label the confirmation step counts.
   */
  abstract protected function kind(): string;

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    return (new TransferInventory())->count($this->kind(), count($this->ids((int) $source->id())));
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $ids = $this->ids((int) $context->source->id());
    if ($ids === []) {
      return;
    }
    $this->database->update($this->entityTypeId())
      ->fields(['workspace_id' => $context->target->id()])
      ->condition('id', $ids, 'IN')
      ->execute();
    $context->touch($this->entityTypeId(), $ids);
  }

  /**
   * The ids of the rows a workspace holds.
   *
   * @return list<int>
   *   The ids.
   */
  protected function ids(int $workspaceId): array {
    return array_values(array_map('intval', $this->database->select($this->entityTypeId(), 'e')
      ->fields('e', ['id'])
      ->condition('workspace_id', $workspaceId)
      ->execute()
      ->fetchCol()));
  }

  /**
   * Names keyed by id of the rows a workspace holds.
   *
   * @return array<int, string>
   *   The names.
   */
  protected function names(int $workspaceId, string $column = 'name'): array {
    return $this->database->select($this->entityTypeId(), 'e')
      ->fields('e', ['id', $column])
      ->condition('workspace_id', $workspaceId)
      ->execute()
      ->fetchAllKeyed();
  }

}
