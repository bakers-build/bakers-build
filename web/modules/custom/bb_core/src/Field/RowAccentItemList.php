<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\RunSign;
use Drupal\bb_core\Run\RunSummary;

/**
 * A ticket row's status rail and run dot, as RunSign decides it.
 *
 * `attention` for a run or runner problem, `running` while a run of the
 * ticket runs; empty otherwise, so the row has no rail.
 */
final class RowAccentItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    $runs = \Drupal::service('bb_core.ticket_run_summary')->forTickets(array_keys($entities));
    $values = [];
    foreach ($entities as $id => $ticket) {
      if ($ticket instanceof BbTicketInterface) {
        $values[$id] = RunSign::tone($ticket, $runs[(int) $id] ?? NULL);
      }
    }
    return $values;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return RunSummary::CACHE['contexts'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return RunSummary::CACHE['tags'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return -1;
  }

}
