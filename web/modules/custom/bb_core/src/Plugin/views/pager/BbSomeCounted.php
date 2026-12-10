<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\pager;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\Attribute\ViewsPager;
use Drupal\views\Plugin\views\pager\Some;

/**
 * A fixed number of items that keeps the counted total for `@total`.
 *
 * Core's `some` pager replaces the count query's total with the shown rows,
 * so "Showing 5 of 7" would read "5 of 5".
 */
#[ViewsPager(
  id: 'bb_some_counted',
  title: new TranslatableMarkup('Display a specified number of items, counting all'),
  help: new TranslatableMarkup('Display a limited number of items; a result area still reads the total.'),
  display_types: ['basic'],
)]
final class BbSomeCounted extends Some {

  /**
   * {@inheritdoc}
   *
   * @param array<int, \Drupal\views\ResultRow> $result
   *   The result rows.
   */
  public function postExecute(&$result): void {
    if (empty($this->view->get_total_rows)) {
      parent::postExecute($result);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function hasMoreRecords(): bool {
    // A results-cache hit restores only the view's total: core copies it to
    // the pager just for pagers that page.
    $this->total_items = $this->total_items ?: (int) $this->view->total_rows;
    return parent::hasMoreRecords();
  }

}
