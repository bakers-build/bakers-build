<?php

declare(strict_types=1);

namespace Drupal\bb_activity\Access;

use Drupal\bb_core\Access\BbReadableParentQueryAccessHandler;

/**
 * Restricts activity listings to the requesting account's readable tickets.
 */
final class BbActivityQueryAccessHandler extends BbReadableParentQueryAccessHandler {

  /**
   * {@inheritdoc}
   */
  protected function parentType(): string {
    return 'bb_ticket';
  }

  /**
   * {@inheritdoc}
   */
  protected function parentField(): string {
    return 'ticket_id';
  }

}
