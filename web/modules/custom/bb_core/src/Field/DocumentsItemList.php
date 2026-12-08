<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Field\EntityReferenceFieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * The ticket's documents: the newest readable comment per document kind.
 *
 * In `TicketDocuments::labels()` order. The rule lives in TicketDocuments;
 * this field hands it to the Documents block and to JSON:API readers.
 */
final class DocumentsItemList extends EntityReferenceFieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $ticket = $this->getEntity();
    if (!$ticket instanceof BbTicketInterface || $ticket->isNew()) {
      return;
    }
    $delta = 0;
    foreach (\Drupal::service('bb_core.ticket_documents')->newest($ticket->id()) as $id) {
      $this->list[$delta] = $this->createItem($delta, ['target_id' => $id]);
      $delta++;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    // Readable comments differ per reader.
    return Cache::mergeContexts($this->getEntity()->getCacheContexts(), ['user']);
  }

}
