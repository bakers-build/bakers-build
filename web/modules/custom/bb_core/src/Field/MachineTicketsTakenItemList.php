<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;

/**
 * How many tickets hold a place on a machine.
 */
final class MachineTicketsTakenItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    // The count is a fact about the machine the reader already sees; the
    // tickets behind it are not listed.
    $results = \Drupal::entityTypeManager()->getStorage('bb_ticket')
      ->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('place_machine', array_keys($entities), 'IN')
      ->groupBy('place_machine')
      ->aggregate('id', 'COUNT')
      ->execute();
    $values = array_fill_keys(array_keys($entities), 0);
    foreach ($results as $result) {
      $values[$result['place_machine']] = (int) $result['id_count'];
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
    return ['bb_ticket_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return -1;
  }

}
