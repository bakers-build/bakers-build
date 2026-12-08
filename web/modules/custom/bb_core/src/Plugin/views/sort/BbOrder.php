<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\sort;

use Drupal\views\Attribute\ViewsSort;
use Drupal\views\Plugin\views\sort\Date;

/**
 * Newest first, or oldest first when the address asks for it.
 *
 * The order menu of `bb_segment` writes the parameter as links, so the
 * listing works without script and the order stays in a pasted link.
 */
#[ViewsSort('bb_order')]
final class BbOrder extends Date {

  /**
   * The query parameter the order menu and this sort share.
   */
  public const PARAMETER = 'order';

  /**
   * Whether a raw query value asks for the oldest first.
   */
  public static function oldestFirst(mixed $raw): bool {
    return $raw === 'oldest';
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    $raw = $this->view->getRequest()->query->get(self::PARAMETER);
    $this->options['order'] = self::oldestFirst($raw) ? 'ASC' : 'DESC';
    parent::query();
  }

}
