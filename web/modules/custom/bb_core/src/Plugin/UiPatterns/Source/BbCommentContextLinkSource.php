<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * One previous or next comment as a link, "Previous: spec".
 */
#[Source(
  id: 'bb_comment_context_link',
  label: new TranslatableMarkup('[bakers.build] Comment context link'),
  description: new TranslatableMarkup('The row comment as a previous or next link of the comment inspector.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_comment', label: new TranslatableMarkup('Comment'), required: TRUE),
  ],
)]
final class BbCommentContextLinkSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The default settings.
   */
  public function defaultSettings(): array {
    return ['direction' => 'previous'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['direction'] = [
      '#type' => 'radios',
      '#title' => $this->t('Direction'),
      '#options' => ['previous' => $this->t('Previous'), 'next' => $this->t('Next')],
      '#default_value' => $this->getSetting('direction'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $comment = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    if (!$comment instanceof BbCommentInterface) {
      return [];
    }
    $arguments = ['@type' => (string) $comment->get('type')->value];
    $build = [
      '#type' => 'component',
      '#component' => 'bb_theme:link-group',
      '#props' => [
        'links' => [
          [
            'url' => $comment->toUrl()->toString(),
            'title' => (string) ($this->getSetting('direction') === 'next'
              ? $this->t('Next: @type', $arguments)
              : $this->t('Previous: @type', $arguments)),
            'target' => '_self',
          ],
        ],
      ],
    ];
    CacheableMetadata::createFromObject($comment)->applyTo($build);
    return $build;
  }

}
