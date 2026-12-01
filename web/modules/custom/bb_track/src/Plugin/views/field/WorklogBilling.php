<?php

declare(strict_types=1);

namespace Drupal\bb_track\Plugin\views\field;

use Drupal\bb_track\Entity\Worklog;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;

/**
 * The "billed · reference" badge of a worklog in a billed sheet.
 */
#[ViewsField('bb_worklog_billing')]
final class WorklogBilling extends FieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query(): void {
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>|string
   *   The badge, or nothing for a row outside a billed sheet.
   */
  public function render(ResultRow $values) {
    $entry = $this->getEntity($values);
    $label = $entry instanceof Worklog ? $entry->billedLabel() : NULL;
    if ($label === NULL) {
      return '';
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:badge',
      '#props' => ['label' => $label, 'tone' => 'neutral'],
      '#cache' => ['max-age' => 0],
    ];
  }

}
