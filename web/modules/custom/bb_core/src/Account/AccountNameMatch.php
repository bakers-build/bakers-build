<?php

declare(strict_types=1);

namespace Drupal\bb_core\Account;

use Drupal\Core\Entity\Query\QueryInterface;

/**
 * Matches accounts by any name they show: username, service or full name.
 */
final class AccountNameMatch {

  /**
   * Narrows a user query to accounts one of whose names matches.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The user query.
   * @param mixed $text
   *   The text to match.
   * @param string $operator
   *   The match operator.
   * @param list<string> $extra
   *   Further user fields to match.
   */
  public static function narrow(QueryInterface $query, mixed $text, string $operator = 'CONTAINS', array $extra = []): void {
    // An optional module owns the service name.
    $installed = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('user');
    $names = $query->orConditionGroup();
    foreach (array_intersect(['name', 'bb_service_name', ...$extra], array_keys($installed)) as $field) {
      $names->condition($field, $text, $operator);
    }
    $query->condition($names);
  }

}
