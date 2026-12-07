<?php

declare(strict_types=1);

namespace Drupal\bb_track\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * The seconds of a ticket's unvoided worklogs, the same for every reader.
 *
 * Empty while nothing is logged, so the row reads a dash.
 */
final class TimeLoggedItemList extends FieldItemList implements CacheableDependencyInterface {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $ticket = $this->getEntity();
    if ($ticket->isNew()) {
      return;
    }
    // The total, not the reader's share of it.
    $result = \Drupal::entityTypeManager()->getStorage('bb_track_worklog')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('ticket_id', $ticket->id())
      ->condition('voided', 1, '<>')
      ->aggregate('duration_seconds', 'SUM')
      ->execute();
    $seconds = (int) ($result[0]['duration_seconds_sum'] ?? 0);
    if ($seconds > 0) {
      $this->list[0] = $this->createItem(0, $seconds);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return ['bb_track_worklog_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return -1;
  }

}
