<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;

/**
 * How many entities reference this one, as the reader may see them.
 *
 * The counted entity type, its reference field and extra conditions are
 * named per field in COUNTS (see ReferenceCounter::count()). A listing row
 * shows the number with the `bb_integer_badge` formatter.
 */
final class ReferenceCountItemList extends FieldItemList implements CacheableDependencyInterface, PageComputedItemListInterface {

  use PageComputedItemListTrait;

  /**
   * Counted entity type, reference field and conditions per host field.
   */
  public const array COUNTS = [
    'bb_group.projects' => ['bb_project', 'group_id', []],
    'bb_project.open_tickets' => ['bb_ticket', 'project_id', ['closed' => 0]],
    'bb_project.conductor_tickets' => [
      'bb_ticket',
      'project_id',
      ['closed' => 0, 'conductor_id' => ['operator' => 'IS NOT NULL']],
    ],
    'bb_project.closed_tickets' => ['bb_ticket', 'project_id', ['closed' => 1]],
    'bb_conductor.open_tickets' => ['bb_ticket', 'conductor_id', ['closed' => 0]],
  ];

  /**
   * {@inheritdoc}
   */
  public static function valuesFor(array $entities, string $field_name): array {
    $first = reset($entities);
    if ($first === FALSE) {
      return [];
    }
    [$type, $field, $conditions] = self::COUNTS[$first->getEntityTypeId() . '.' . $field_name];
    return \Drupal::service('bb_core.reference_counter')->count($type, $field, array_keys($entities), $conditions);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    // Counts run with access checks: the number is the reader's own.
    return ['user'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    // Any counted entity saved anywhere must recount.
    return array_values(\Drupal::entityTypeManager()->getDefinition(self::COUNTS[$this->getEntity()->getEntityTypeId() . '.' . $this->getName()][0])->getListCacheTags());
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return -1;
  }

}
