<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\area;

use Drupal\Core\Form\FormStateInterface;
use Drupal\views\Attribute\ViewsArea;
use Drupal\views\Plugin\views\area\TextCustom;

/**
 * The configured text as a `bb_theme:note`, with a lead and a tone.
 */
#[ViewsArea('bb_note')]
final class BbNote extends TextCustom {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The option defaults.
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['lead'] = ['default' => ''];
    $options['tone'] = ['default' => 'neutral'];
    return $options;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state): void {
    parent::buildOptionsForm($form, $form_state);
    $form['lead'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Lead'),
      '#default_value' => $this->options['lead'],
    ];
    $form['tone'] = [
      '#type' => 'select',
      '#title' => $this->t('Tone'),
      '#options' => [
        'neutral' => $this->t('Neutral'),
        'attention' => $this->t('Attention'),
        'success' => $this->t('Success'),
      ],
      '#default_value' => $this->options['tone'],
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  public function render($empty = FALSE) {
    $build = parent::render($empty);
    if (!isset($build['#markup'])) {
      return $build;
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => $this->options['tone'], 'lead' => $this->globalTokenReplace($this->options['lead'])],
      '#slots' => ['body' => ['#markup' => $build['#markup']]],
    ];
  }

}
