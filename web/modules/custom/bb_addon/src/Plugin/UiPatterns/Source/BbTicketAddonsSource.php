<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_addon\AddonRepository;
use Drupal\bb_addon\AddonSlots;
use Drupal\bb_addon\Controller\TicketAddonsController;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ticket's Addons card for one extension point (slot).
 *
 * Present whenever an addon of the ticket's conductor declares the slot, empty
 * otherwise. The More → Addons dialog renders a copy with every addon.
 */
#[Source(
  id: 'bb_ticket_addons',
  label: new TranslatableMarkup('[bakers.build] Ticket addons'),
  description: new TranslatableMarkup('The ticket Addons card, for one slot, for a ticket whose runner runs addons in it.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketAddonsSource extends SourcePluginBase {

  /**
   * Tells whether the ticket's conductor runs addons.
   */
  protected AddonRepository $repository;

  /**
   * Builds the card.
   */
  protected TicketAddonsController $controller;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $source = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $source->repository = $container->get('bb_addon.repository');
    $source->controller = TicketAddonsController::create($container);
    return $source;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The default settings.
   */
  public function defaultSettings(): array {
    return ['slot' => AddonSlots::OVERVIEW_SIDEBAR];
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
    $form['slot'] = [
      '#type' => 'select',
      '#title' => $this->t('Extension point'),
      '#options' => array_combine(AddonSlots::ALL, AddonSlots::ALL),
      '#default_value' => $this->getSetting('slot'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = [];
    $ticket = $this->ticket();
    if ($ticket !== NULL && $this->repository->forTicket($ticket) !== []) {
      $build = $this->controller->card($ticket, (string) $this->getSetting('slot'));
    }
    if ($ticket !== NULL) {
      CacheableMetadata::createFromObject($ticket)
        ->addCacheTags(['bb_addon_list'])
        ->addCacheContexts(['user'])
        ->applyTo($build);
    }
    return $build;
  }

  /**
   * Returns the ticket context, if present.
   */
  private function ticket(): ?BbTicketInterface {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return NULL;
    }
    return $entity instanceof BbTicketInterface ? $entity : NULL;
  }

}
