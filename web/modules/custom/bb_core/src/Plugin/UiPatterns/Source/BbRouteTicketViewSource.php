<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The route's ticket in a view mode, for a ticket tab page built by a view.
 *
 * The route already requires view access to the ticket; the view builder
 * carries the ticket's own cacheability.
 */
#[Source(
  id: 'bb_route_ticket_view',
  label: new TranslatableMarkup('[bakers.build] Route ticket in a view mode'),
  description: new TranslatableMarkup("The page's ticket rendered in a view mode, such as its inspector rail."),
  prop_types: ['slot'],
)]
final class BbRouteTicketViewSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultSettings(): array {
    return ['view_mode' => 'inspector'];
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form['view_mode'] = [
      '#type' => 'textfield',
      '#title' => $this->t('View mode'),
      '#default_value' => $this->getSetting('view_mode') ?? 'inspector',
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if (!$ticket instanceof BbTicketInterface) {
      return ['#cache' => ['contexts' => ['route']]];
    }
    return $this->entityTypeManager->getViewBuilder('bb_ticket')
      ->view($ticket, (string) ($this->getSetting('view_mode') ?? 'inspector'));
  }

}
