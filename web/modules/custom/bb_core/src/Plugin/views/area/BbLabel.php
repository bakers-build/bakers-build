<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\area;

use Drupal\views\Attribute\ViewsArea;
use Drupal\views\Plugin\views\area\TextCustom;

/**
 * The configured text as a faint `bb_theme:text` label, e.g. over a list.
 */
#[ViewsArea('bb_label')]
final class BbLabel extends TextCustom {

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function render($empty = FALSE) {
    if ($empty && empty($this->options['empty'])) {
      return [];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => [
        'text' => $this->globalTokenReplace($this->options['content']),
        'as' => 'span',
        'size' => 'meta',
        'tone' => 'faint',
      ],
    ];
  }

}
