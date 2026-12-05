<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer;

use Drupal\Core\Session\AccountInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;

/**
 * The state one running transfer shares between its steps.
 */
final class TransferContext {

  /**
   * Ids of the groups moved to the target.
   *
   * @var list<int>
   */
  public array $movedGroupIds = [];

  /**
   * Ids of the tickets whose projects moved to the target.
   *
   * @var list<int>
   */
  public array $movedTicketIds = [];

  /**
   * Entity ids written directly, keyed by entity type, for cache resets.
   *
   * @var array<string, array<int, int>>
   */
  private array $touched = [];

  /**
   * Callbacks to run once the transaction is committed.
   *
   * @var list<callable(): void>
   */
  private array $afterCommit = [];

  /**
   * Callbacks to run when the transaction is rolled back.
   *
   * @var list<callable(): void>
   */
  private array $onRollback = [];

  public function __construct(
    public readonly BbWorkspaceInterface $source,
    public readonly BbWorkspaceInterface $target,
    public readonly AccountInterface $actor,
  ) {}

  /**
   * Records entities written past their storage.
   *
   * @param string $entityTypeId
   *   The entity type.
   * @param iterable<int|string> $ids
   *   The written ids.
   */
  public function touch(string $entityTypeId, iterable $ids): void {
    foreach ($ids as $id) {
      $this->touched[$entityTypeId][(int) $id] = (int) $id;
    }
  }

  /**
   * Entity ids written past their storage, keyed by entity type.
   *
   * @return array<string, list<int>>
   *   The ids per entity type.
   */
  public function touched(): array {
    return array_map('array_values', $this->touched);
  }

  /**
   * Runs a callback once the transaction is committed.
   */
  public function afterCommit(callable $callback): void {
    $this->afterCommit[] = $callback;
  }

  /**
   * Runs a callback when the transaction is rolled back.
   */
  public function onRollback(callable $callback): void {
    $this->onRollback[] = $callback;
  }

  /**
   * Runs the after-commit callbacks.
   */
  public function committed(): void {
    foreach ($this->afterCommit as $callback) {
      $callback();
    }
  }

  /**
   * Runs the rollback callbacks, latest first.
   */
  public function rolledBack(): void {
    foreach (array_reverse($this->onRollback) as $callback) {
      $callback();
    }
  }

}
