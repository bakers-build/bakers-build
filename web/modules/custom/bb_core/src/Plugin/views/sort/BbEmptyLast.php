<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\sort;

use Drupal\views\Attribute\ViewsSort;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\Plugin\views\sort\SortPluginBase;

/**
 * Sorts by a value with empty (NULL or 0) values last, whatever the order.
 *
 * Databases disagree on where NULL sorts; a ticket without priority must come
 * after every prioritised one on each driver.
 */
#[ViewsSort('bb_empty_last')]
final class BbEmptyLast extends SortPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    if (!$this->query instanceof Sql) {
      throw new \LogicException('bb_empty_last sorts SQL views only.');
    }
    $this->ensureMyTable();
    $column = $this->tableAlias . '.' . $this->realField;
    $this->query->addOrderBy(NULL, "CASE WHEN $column IS NULL OR $column = 0 THEN 1 ELSE 0 END", 'ASC', $this->tableAlias . '_' . $this->realField . '_empty');
    $this->query->addOrderBy($this->tableAlias, $this->realField, $this->options['order']);
  }

}
