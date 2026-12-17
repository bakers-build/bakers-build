<?php

declare(strict_types=1);

namespace Drupal\bb_addon\WorkspaceTransfer;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * Keeps every conductor's addons on rows of the target workspace.
 *
 * An identical target row (same name, version and fingerprint) takes the
 * source row's conductors and the source row goes; any other row moves.
 * Direct writes: `BbAddon::preSave()` keeps the workspace immutable for
 * every ordinary save.
 */
final class AddonStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $plan = $this->plan((int) $source->id(), (int) $target->id());
    return (new TransferInventory())
      ->count((string) $this->t('Addon registrations merged'), count($plan['merge']))
      ->count((string) $this->t('Addon registrations moved'), count($plan['move']));
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    $plan = $this->plan((int) $context->source->id(), (int) $context->target->id());
    foreach ($plan['merge'] as $sourceId => $targetId) {
      $listed = $this->conductors($targetId);
      $delta = 1 + (int) $this->database->query('SELECT MAX([delta]) FROM {bb_addon__conductors} WHERE [entity_id] = :id', [':id' => $targetId])->fetchField();
      foreach (array_diff($this->conductors($sourceId), $listed) as $conductor) {
        $this->database->insert('bb_addon__conductors')->fields([
          'bundle' => 'bb_addon',
          'deleted' => 0,
          'entity_id' => $targetId,
          'revision_id' => $targetId,
          'langcode' => 'und',
          'delta' => $delta++,
          'conductors_target_id' => $conductor,
        ])->execute();
      }
      $this->database->delete('bb_addon__conductors')->condition('entity_id', $sourceId)->execute();
      $this->database->delete('bb_addon')->condition('id', $sourceId)->execute();
      $context->touch('bb_addon', [$sourceId, $targetId]);
    }
    if ($plan['move'] !== []) {
      $this->database->update('bb_addon')
        ->fields(['workspace_id' => $context->target->id()])
        ->condition('id', $plan['move'], 'IN')
        ->execute();
      $context->touch('bb_addon', $plan['move']);
    }
  }

  /**
   * Source rows to merge into a target row, and source rows to move.
   *
   * @return array{merge: array<int, int>, move: list<int>}
   *   Merges (source id => target id) and moves.
   */
  private function plan(int $sourceId, int $targetId): array {
    $targets = [];
    foreach ($this->rows($targetId) as $id => $identity) {
      $targets[$identity] ??= $id;
    }
    $plan = ['merge' => [], 'move' => []];
    foreach ($this->rows($sourceId) as $id => $identity) {
      if (isset($targets[$identity])) {
        $plan['merge'][$id] = $targets[$identity];
        continue;
      }
      $plan['move'][] = $id;
    }
    return $plan;
  }

  /**
   * The identity (name, version, fingerprint) of each addon row of a workspace.
   *
   * @return array<int, string>
   *   Identities keyed by row id, in id order.
   */
  private function rows(int $workspaceId): array {
    $rows = [];
    $result = $this->database->select('bb_addon', 'a')
      ->fields('a', ['id', 'name', 'version', 'fingerprint'])
      ->condition('workspace_id', $workspaceId)
      ->orderBy('id')
      ->execute();
    foreach ($result->fetchAll(FetchAs::Associative) as $row) {
      $rows[(int) $row['id']] = implode("\0", [$row['name'], $row['version'], $row['fingerprint']]);
    }
    return $rows;
  }

  /**
   * The conductor ids a row lists.
   *
   * @return list<int>
   *   The ids.
   */
  private function conductors(int $addonId): array {
    return array_values(array_map('intval', $this->database->select('bb_addon__conductors', 'c')
      ->fields('c', ['conductors_target_id'])
      ->condition('entity_id', $addonId)
      ->execute()
      ->fetchCol()));
  }

}
