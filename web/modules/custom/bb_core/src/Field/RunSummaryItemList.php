<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\bb_core\Run\RunSummary;

/**
 * How often a ticket has run, as the reader may see its runs.
 *
 * Empty for a ticket without visible runs, so its row stays quiet; the
 * `bb_run_summary` formatter adds the newest run's state and time.
 */
final class RunSummaryItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    $values = [];
    foreach (\Drupal::service('bb_core.ticket_run_summary')->forTickets(array_keys($entities)) as $id => $summary) {
      $values[$id] = $summary->count > 0 ? $summary->count : NULL;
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
