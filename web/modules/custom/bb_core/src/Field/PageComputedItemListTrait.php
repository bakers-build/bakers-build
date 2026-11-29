<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * Computes one entity's value through the page-wide valuesFor().
 *
 * @see \Drupal\bb_core\Field\PageComputedItemListInterface
 */
trait PageComputedItemListTrait {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $entity = $this->getEntity();
    if ($entity->isNew()) {
      return;
    }
    $value = static::valuesFor([$entity->id() => $entity], $this->getFieldDefinition()->getName())[$entity->id()] ?? NULL;
    if ($value !== NULL) {
      $this->list[0] = $this->createItem(0, $value);
    }
  }

}
