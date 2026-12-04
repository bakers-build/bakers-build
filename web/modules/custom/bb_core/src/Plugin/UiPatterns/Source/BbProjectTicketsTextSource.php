<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Ticket\ProjectOverviewTickets;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A text shown only while the viewer may view a ticket of the project.
 *
 * A zone with a description always renders; an Overview zone over a project
 * without visible tickets must not, so its description comes from here.
 */
#[Source(
  id: 'bb_project_tickets_text',
  label: new TranslatableMarkup('[bakers.build] Text while the project has tickets'),
  description: new TranslatableMarkup('The text, or nothing while the viewer sees no ticket of the project.'),
  prop_types: ['string'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_project', label: new TranslatableMarkup('Project'), required: TRUE),
  ],
)]
final class BbProjectTicketsTextSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Answers whether the viewer sees a ticket of the project.
   */
  protected ProjectOverviewTickets $overview;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->overview = $container->get(ProjectOverviewTickets::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The default settings.
   */
  public function defaultSettings(): array {
    return ['text' => ''] + parent::defaultSettings();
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
    $form['text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Text'),
      '#default_value' => $this->getSetting('text'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $project = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return '';
    }
    if (!$project instanceof BbProjectInterface || $project->isNew() || !$this->overview->hasTickets($project)) {
      return '';
    }
    return (string) $this->getSetting('text');
  }

  /**
   * {@inheritdoc}
   */
  public function alterComponent(array $element): array {
    $element = parent::alterComponent($element);
    // Memberships decide which tickets the viewer sees.
    $metadata = CacheableMetadata::createFromRenderArray($element)
      ->addCacheTags(['bb_ticket_list', 'og_membership_list'])
      ->addCacheContexts(['user']);
    $metadata->applyTo($element);
    return $element;
  }

}
