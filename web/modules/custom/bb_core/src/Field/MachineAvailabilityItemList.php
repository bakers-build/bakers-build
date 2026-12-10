<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;

/**
 * A machine's availability: `disabled` when it has runners and none is active.
 *
 * Empty otherwise, so the listing shows no badge for a working machine.
 */
final class MachineAvailabilityItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    $results = \Drupal::entityTypeManager()->getStorage('bb_conductor')
      ->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('machine', array_keys($entities), 'IN')
      ->groupBy('machine')
      ->aggregate('active', 'MAX')
      ->execute();
    $values = array_fill_keys(array_keys($entities), NULL);
    foreach ($results as $result) {
      if (!(int) $result['active_max']) {
        $values[$result['machine']] = 'disabled';
      }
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
    return ['bb_conductor_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return -1;
  }

}
