<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * HTMX attributes that reload one zone of the entity's page.
 *
 * The control fetches the page's main content and swaps the zone alone, so
 * forms elsewhere on the page keep their unsent input.
 */
#[Source(
  id: 'bb_htmx_refresh',
  label: new TranslatableMarkup('[bakers.build] HTMX zone refresh'),
  description: new TranslatableMarkup('Attributes that reload the zone with the given id from the entity page.'),
  prop_types: ['attributes'],
  context_definitions: [
    'entity' => new ContextDefinition('entity', label: new TranslatableMarkup('Entity'), required: TRUE),
  ],
)]
final class BbHtmxRefreshSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The default settings.
   */
  public function defaultSettings(): array {
    return ['zone' => ''];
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
    $form['zone'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Zone element id'),
      '#default_value' => $this->getSetting('zone'),
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    $zone = '#' . $this->getSetting('zone');
    if (!$entity instanceof EntityInterface || $entity->isNew() || $zone === '#') {
      return [];
    }
    return (new Htmx())->get($entity->toUrl())->onlyMainContent()
      ->target($zone)->select($zone)
      ->swap('outerHTML')->pushUrl(FALSE)->getAttributes()->toArray();
  }

}
