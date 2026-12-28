<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * A machine's address: the direct one, else the private network's, else none.
 */
final class MachineConnectionUrlItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   *
   * On every read: a registration changes the parts of a loaded machine.
   */
  protected function ensureComputedValue(): void {
    $this->list = [];
    $this->computeValue();
  }

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $machine = $this->getEntity();
    assert($machine instanceof BbMachineInterface);
    $url = $machine->getDirectUrl() ?? $machine->getPrivateUrl();
    if ($url !== NULL) {
      $this->list[0] = $this->createItem(0, $url);
    }
  }

}
