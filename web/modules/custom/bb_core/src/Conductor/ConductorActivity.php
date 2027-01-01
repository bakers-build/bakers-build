<?php

declare(strict_types=1);

namespace Drupal\bb_core\Conductor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\ConditionInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Which conductors get work, as a query, and the stored switch behind it.
 *
 * @see \Drupal\bb_core\Entity\BbConductorInterface::isActive()
 */
final class ConductorActivity {

  /**
   * The condition that a conductor and its machine, if any, are enabled.
   *
   * Reads the disabled machines first: a join to bb_machine in an
   * access-checked query would drop conductors whose machine the account
   * cannot see.
   */
  public static function condition(EntityTypeManagerInterface $entity_type_manager, QueryInterface $query): ConditionInterface {
    $active = $query->andConditionGroup()->condition('active', 1);
    $disabled = self::disabledMachineIds($entity_type_manager);
    if ($disabled !== []) {
      $active->condition($query->orConditionGroup()
        ->notExists('machine')
        ->condition('machine', $disabled, 'NOT IN'));
    }
    return $active;
  }

  /**
   * The ids of the disabled machines.
   *
   * @return list<int|string>
   *   The machine ids.
   */
  public static function disabledMachineIds(EntityTypeManagerInterface $entity_type_manager): array {
    return array_values($entity_type_manager->getStorage('bb_machine')->getQuery()
      ->accessCheck(FALSE)
      ->condition('active', 0)
      ->execute());
  }

  /**
   * Saves an entry without changing its stored switch.
   *
   * A heartbeat saves the whole entity, and may have loaded it before someone
   * disabled it. The row stays locked from the read to the save, so a disable
   * that is still moving tickets is waited for, not overwritten.
   */
  public static function saveKeepingStored(BbConductorInterface|BbMachineInterface $entry): void {
    $database = \Drupal::database();
    $transaction = $database->startTransaction();
    if (!$entry->isNew()) {
      $select = $database->select((string) $entry->getEntityType()->getBaseTable(), 'e');
      $select->fields('e', ['active']);
      $select->condition('id', (string) $entry->id());
      $select->forUpdate();
      $entry->set('active', (bool) $select->execute()->fetchField());
    }
    $entry->save();
    unset($transaction);
  }

}
