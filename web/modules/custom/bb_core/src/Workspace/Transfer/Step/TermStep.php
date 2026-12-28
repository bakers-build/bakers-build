<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Hook\ThreadHooks;
use Drupal\bb_core\Workspace\Transfer\TransferContext;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferStepInterface;

/**
 * Reuses the target's terms where they match, and moves the rest.
 *
 * A source term matches a target term of the same vocabulary by key, else by
 * name, case-insensitively. Tickets, templates and threads are repointed to
 * the match with direct writes, so no label reaction, activity or notification
 * fires; the source term stays behind unused. A term without a match moves.
 * A started thread ends first when its label would get another name: the label
 * may choose its agent or runtime.
 */
final class TermStep implements WorkspaceTransferStepInterface {

  use StringTranslationTrait;

  /**
   * The single-value term references per entity type.
   */
  private const array COLUMNS = [
    'bb_ticket' => ['ticket_type', 'recipe'],
    'bb_ticket_template' => ['ticket_type', 'recipe'],
    'bb_thread' => [],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ThreadHooks $threadHooks,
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
    [$matches, $moves, , $renamed] = $this->plan((int) $context->source->id(), (int) $context->target->id());
    foreach ($renamed as $old) {
      $this->threadHooks->endThreadsWithLabel($old);
    }
    foreach ($matches as $old => $new) {
      foreach (self::COLUMNS as $table => $columns) {
        foreach ($columns as $column) {
          $ids = $this->database->select($table, 'e')->fields('e', ['id'])->condition($column, $old)->execute()->fetchCol();
          if ($ids !== []) {
            // By the old value: a common type spans too many ids to list.
            $this->database->update($table)->fields([$column => $new])->condition($column, $old)->execute();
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
    $rows = $this->database->select($labels, 'l')
      ->fields('l', ['entity_id', 'delta'])
      ->condition('labels_target_id', $old)
      ->execute()
      ->fetchAll(FetchAs::Associative);
    foreach ($rows as ['entity_id' => $entityId, 'delta' => $delta]) {
      $has = (bool) $this->database->select($labels, 'l')->fields('l', ['entity_id'])
        ->condition('entity_id', $entityId)->condition('labels_target_id', $new)->range(0, 1)->execute()->fetchField();
      $query = $has ? $this->database->delete($labels) : $this->database->update($labels)->fields(['labels_target_id' => $new]);
      $query->condition('entity_id', $entityId)->condition('delta', $delta)->execute();
      $context->touch($table, [$entityId]);
    }
  }

  /**
   * Which source terms match a target term, which move, which are ambiguous.
   *
   * @return array{0: array<int, int>, 1: list<int>, 2: list<string>, 3: list<int>}
   *   Matches (source id => target id), ids to move, ambiguous names, ids of
   *   matched terms with another name in the target.
   */
  private function plan(int $sourceId, int $targetId): array {
    $byKey = [];
    $byName = [];
    $targetTerms = $this->terms($targetId);
    foreach ($targetTerms as $id => [$vid, $name, $key]) {
      if ($key !== '') {
        $byKey[$vid . ':' . $key] = $id;
      }
      $byName[$vid . ':' . $name] = $id;
    }
    $matches = $moves = $ambiguous = $renamed = [];
    foreach ($this->terms($sourceId) as $id => [$vid, $name, $key, $label]) {
      $byItsKey = $key === '' ? NULL : ($byKey[$vid . ':' . $key] ?? NULL);
      $byItsName = $byName[$vid . ':' . $name] ?? NULL;
      if ($byItsKey !== NULL && $byItsName !== NULL && $byItsKey !== $byItsName) {
        $ambiguous[] = $label;
        continue;
      }
      $match = $byItsKey ?? $byItsName;
      if ($match === NULL) {
        $moves[] = $id;
        continue;
      }
      $matches[$id] = $match;
      if ($targetTerms[$match][3] !== $label) {
        $renamed[] = $id;
      }
    }
    return [$matches, $moves, $ambiguous, $renamed];
  }

  /**
   * The terms of a workspace, keyed by id.
   *
   * @return array<int, array{0: string, 1: string, 2: string, 3: string}>
   *   Vocabulary, lower-cased name, lower-cased key (empty when none) and
   *   the name as written.
   */
  private function terms(int $workspaceId): array {
    $terms = [];
    $result = $this->database->select('bb_term', 't')
      ->fields('t', ['id', 'vid', 'name', 'key'])
      ->condition('workspace_id', $workspaceId)
      ->orderBy('id')
      ->execute();
    foreach ($result->fetchAll(FetchAs::Associative) as $row) {
      $name = (string) $row['name'];
      $terms[(int) $row['id']] = [
        (string) $row['vid'],
        mb_strtolower($name),
        mb_strtolower((string) $row['key']),
        $name,
      ];
    }
    return $terms;
  }

}
