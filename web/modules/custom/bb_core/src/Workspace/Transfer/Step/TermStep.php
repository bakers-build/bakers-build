<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\Core\Database\Connection;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * Reuses the target's terms where they match, and moves the rest.
 *
 * A source term matches a target term of the same vocabulary by key, else by
 * name, case-insensitively. Tickets and templates are repointed to the match
 * with direct writes, so no label reaction, activity or notification fires;
 * the source term stays behind unused. A term without a match moves.
 */
final class TermStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  /**
   * The single-value term references per entity type.
   */
  private const array COLUMNS = [
    'bb_ticket' => ['ticket_type', 'recipe'],
    'bb_ticket_template' => ['ticket_type', 'recipe'],
  ];

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function inventory(BbWorkspaceInterface $source, BbWorkspaceInterface $target): TransferInventory {
    $inventory = new TransferInventory();
    [$matches, $moves, $ambiguous] = $this->plan((int) $source->id(), (int) $target->id());
    $inventory->count((string) $this->t('Terms reused from the target'), count($matches));
    $inventory->count((string) $this->t('Terms moved'), count($moves));
    foreach ($ambiguous as $name) {
      $inventory->refuse($this->t('The term %name matches one target term by key and another by name.', ['%name' => $name]));
    }
    return $inventory;
  }

  /**
   * {@inheritdoc}
   */
  public function apply(TransferContext $context): void {
    [$matches, $moves] = $this->plan((int) $context->source->id(), (int) $context->target->id());
    foreach ($matches as $old => $new) {
      foreach (self::COLUMNS as $table => $columns) {
        foreach ($columns as $column) {
          $ids = $this->database->select($table, 'e')->fields('e', ['id'])->condition($column, $old)->execute()->fetchCol();
          if ($ids !== []) {
            $this->database->update($table)->fields([$column => $new])->condition('id', $ids, 'IN')->execute();
            $context->touch($table, $ids);
          }
        }
        $this->repointLabels($table, $old, $new, $context);
      }
    }
    if ($moves !== []) {
      $this->database->update('bb_term')
        ->fields(['workspace_id' => $context->target->id()])
        ->condition('id', $moves, 'IN')
        ->execute();
      $context->touch('bb_term', $moves);
    }
  }

  /**
   * Repoints label rows, dropping a row whose entity already has the match.
   */
  private function repointLabels(string $table, int $old, int $new, TransferContext $context): void {
    $labels = $table . '__labels';
    $rows = $this->database->select($labels, 'l')->fields('l', ['entity_id', 'delta'])->condition('labels_target_id', $old)->execute()->fetchAll();
    foreach ($rows as $row) {
      $has = (bool) $this->database->select($labels, 'l')->fields('l', ['entity_id'])
        ->condition('entity_id', $row->entity_id)->condition('labels_target_id', $new)->range(0, 1)->execute()->fetchField();
      $query = $has ? $this->database->delete($labels) : $this->database->update($labels)->fields(['labels_target_id' => $new]);
      $query->condition('entity_id', $row->entity_id)->condition('delta', $row->delta)->execute();
      $context->touch($table, [$row->entity_id]);
    }
  }

  /**
   * Which source terms match a target term, which move, which are ambiguous.
   *
   * @return array{0: array<int, int>, 1: list<int>, 2: list<string>}
   *   Matches (source id => target id), ids to move, ambiguous names.
   */
  private function plan(int $sourceId, int $targetId): array {
    $byKey = [];
    $byName = [];
    foreach ($this->terms($targetId) as $term) {
      if ((string) $term->key !== '') {
        $byKey[$term->vid][mb_strtolower((string) $term->key)] = (int) $term->id;
      }
      $byName[$term->vid][mb_strtolower((string) $term->name)] = (int) $term->id;
    }
    $matches = $moves = $ambiguous = [];
    foreach ($this->terms($sourceId) as $term) {
      $key = (string) $term->key !== '' ? ($byKey[$term->vid][mb_strtolower((string) $term->key)] ?? NULL) : NULL;
      $name = $byName[$term->vid][mb_strtolower((string) $term->name)] ?? NULL;
      if ($key !== NULL && $name !== NULL && $key !== $name) {
        $ambiguous[] = (string) $term->name;
      }
      elseif (($key ?? $name) !== NULL) {
        $matches[(int) $term->id] = $key ?? $name;
      }
      else {
        $moves[] = (int) $term->id;
      }
    }
    return [$matches, $moves, $ambiguous];
  }

  /**
   * The terms of a workspace.
   *
   * @return list<object>
   *   Rows with id, vid, name and key.
   */
  private function terms(int $workspaceId): array {
    return $this->database->select('bb_term', 't')
      ->fields('t', ['id', 'vid', 'name', 'key'])
      ->condition('workspace_id', $workspaceId)
      ->orderBy('id')
      ->execute()
      ->fetchAll();
  }

}
