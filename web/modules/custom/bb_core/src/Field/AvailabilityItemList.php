<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * Why a runner or a machine gets no work; empty while it does.
 *
 * ConductorDeactivationHooks invalidates the runners of a switched machine.
 */
final class AvailabilityItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * The values and their labels.
   */
  public const array LABELS = [
    'disabled' => 'Disabled',
    'machine_disabled' => 'Machine disabled',
  ];

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $value = self::valueOf($this->getEntity());
    if ($value !== NULL) {
      $this->list[0] = $this->createItem(0, $value);
    }
  }

  /**
   * The label of an entity's availability, or an empty string.
   */
  public static function labelOf(EntityInterface $entity): string {
    return self::LABELS[self::valueOf($entity) ?? ''] ?? '';
  }

  /**
   * The key of LABELS that holds for an entity, or NULL.
   */
  private static function valueOf(EntityInterface $entity): ?string {
    if (($entity instanceof BbConductorInterface || $entity instanceof BbMachineInterface) && !$entity->isPublished()) {
      return 'disabled';
    }
    return $entity instanceof BbConductorInterface && !$entity->isActive() ? 'machine_disabled' : NULL;
  }

}
