<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;

/**
 * Whether a machine is online: `online` with an online runner, else `offline`.
 */
final class MachineRunnerStatusItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    // ConductorReaper sets silent runners offline, so the stored status holds.
    $results = \Drupal::entityTypeManager()->getStorage('bb_conductor')
      ->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('machine', array_keys($entities), 'IN')
      ->condition('status', 'online')
      ->groupBy('machine')
      ->execute();
    $values = array_fill_keys(array_keys($entities), 'offline');
    foreach ($results as $result) {
      $values[$result['machine']] = 'online';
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
