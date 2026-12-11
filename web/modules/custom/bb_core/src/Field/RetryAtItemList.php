<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Computes when a ticket waiting after failed runs may be claimed again.
 */
final class RetryAtItemList extends FieldItemList implements CacheableDependencyInterface {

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
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    // The wait ends with time alone, which no cache tag tracks.
    return 0;
  }

}
