<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\entity\QueryAccess\Condition;
use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\entity\QueryAccess\ViewsQueryAlter;
use Drupal\views\Plugin\views\query\Sql;

/**
 * Maps a traversing query-access condition onto Views correctly.
 *
 * The entity module splits `ticket_id.entity.project_id` once and filters
 * `ticket_id` by project ids. This turns such a condition into
 * `ticket_id IN (SELECT id FROM <target> WHERE project_id …)` first, so a
 * View over runs or comments gets the same scope as an entity query.
 *
 * Extends the entity module's @internal class: only mapConditions() differs,
 * and entity's own hook resolves the service by that class name.
 *
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass
 */
final class BbViewsQueryAlter extends ViewsQueryAlter {

  /**
   * {@inheritdoc}
   */
  protected function mapConditions(ConditionGroup $conditions, Sql $query, array $base_table, array $field_storage_definitions, DefaultTableMapping $table_mapping) {
    return parent::mapConditions($this->resolveTraversals($conditions, $field_storage_definitions), $query, $base_table, $field_storage_definitions, $table_mapping);
  }

  /**
   * Copies a condition group with each traversal replaced by a subquery.
   *
   * @param \Drupal\entity\QueryAccess\ConditionGroup $conditions
   *   The access conditions.
   * @param \Drupal\Core\Field\FieldStorageDefinitionInterface[] $field_storage_definitions
   *   The base entity type's field storage definitions.
   */
  private function resolveTraversals(ConditionGroup $conditions, array $field_storage_definitions): ConditionGroup {
    $resolved = new ConditionGroup($conditions->getConjunction());
    foreach ($conditions->getConditions() as $condition) {
      if ($condition instanceof ConditionGroup) {
        $resolved->addCondition($this->resolveTraversals($condition, $field_storage_definitions));
        continue;
      }
      $parts = explode('.', $condition->getField());
      if (count($parts) === 3 && $parts[1] === 'entity' && isset($field_storage_definitions[$parts[0]])) {
        $target_type = (string) $field_storage_definitions[$parts[0]]->getSetting('target_type');
        $resolved->addCondition($parts[0], $this->targetIds($target_type, $parts[2], $condition), 'IN');
        continue;
      }
      $resolved->addCondition($condition->getField(), $condition->getValue(), $condition->getOperator());
    }
    return $resolved;
  }

  /**
   * Selects the ids of the target entities matching one condition.
   */
  private function targetIds(string $target_type, string $field, Condition $condition): SelectInterface {
    $storage = $this->entityTypeManager->getStorage($target_type);
    $definition = $this->entityFieldManager->getFieldStorageDefinitions($target_type)[$field] ?? NULL;
    $mapping = $storage instanceof SqlEntityStorageInterface ? $storage->getTableMapping() : NULL;
    // Fail loudly: a silently dropped term would widen the read scope.
    if ($definition === NULL || !$mapping instanceof DefaultTableMapping || $mapping->requiresDedicatedTableStorage($definition)) {
      throw new \LogicException(sprintf('Cannot map the traversal to %s.%s in Views.', $target_type, $field));
    }
    $id_key = (string) $this->entityTypeManager->getDefinition($target_type)->getKey('id');
    return $this->connection->select($mapping->getFieldTableName($field), 't')
      ->fields('t', [$id_key])
      ->condition('t.' . $mapping->getFieldColumnName($definition, (string) $definition->getMainPropertyName()), $condition->getValue(), $condition->getOperator());
  }

}
