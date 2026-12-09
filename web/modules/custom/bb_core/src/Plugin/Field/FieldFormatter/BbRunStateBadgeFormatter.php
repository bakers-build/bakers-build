<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbRun;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;

/**
 * A run state as a `bb_theme:badge` with its tone and one mark, the dot.
 */
#[FieldFormatter(
  id: 'bb_run_state_badge',
  label: new TranslatableMarkup('Run state badge'),
  field_types: ['state'],
)]
final class BbRunStateBadgeFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   *
   * @return array<int, array<string, mixed>>
   *   One badge per item.
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      if (!$item instanceof StateItemInterface) {
        continue;
      }
      $state = (string) $item->getId();
      $tone = BbRun::STATE_MARKS[$state][1] ?? 'neutral';
      $elements[$delta] = [
        '#type' => 'component',
        '#component' => 'bb_theme:badge',
        '#props' => [
          'label' => (string) ($item->getLabel() ?? $state),
          'tone' => $tone,
          'dot' => TRUE,
          // The neutral run chip; only its dot carries the tone, and pulses
          // while the run runs.
          'appearance' => 'outline',
          'pulse' => $state === 'running',
        ],
      ];
    }
    return $elements;
  }

}
