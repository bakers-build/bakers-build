<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;

/**
 * A machine's last run: the latest heartbeat of its conductors.
 *
 * Empty while no conductor on the machine has reported.
 */
final class MachineLastRunItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    // The heartbeat is a fact about the machine the reader already sees; the
    // conductors behind it are not listed.
    $results = \Drupal::entityTypeManager()->getStorage('bb_conductor')
      ->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('machine', array_keys($entities), 'IN')
      ->condition('last_seen', 0, '>')
      ->groupBy('machine')
      ->aggregate('last_seen', 'MAX')
      ->execute();
    $values = array_fill_keys(array_keys($entities), NULL);
    foreach ($results as $result) {
      $values[$result['machine']] = (int) $result['last_seen_max'];
    }
    return $values;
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
    // Any conductor heartbeat may be the newest.
    return ['bb_conductor_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return -1;
  }

}
