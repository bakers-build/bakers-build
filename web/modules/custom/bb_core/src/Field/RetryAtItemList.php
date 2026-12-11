<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Computes when a ticket waiting after failed runs may be claimed again.
 *
 * Its items are UncachedTimestampItem, so a pending wait is never cached.
 */
final class RetryAtItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $ticket = $this->getEntity();
    if (!$ticket instanceof BbTicketInterface) {
      return;
    }
    $at = \Drupal::service('bb_core.failed_run_circuit_breaker')->retryAt($ticket);
    // Only a pending wait is an instant worth naming.
    if ($at > \Drupal::time()->getRequestTime()) {
      $this->list[0] = $this->createItem(0, $at);
    }
  }

}
