<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\views\area\BbSubTicketsLink;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The route ticket's sub-tickets, or a deployment's tickets, as one zone.
 *
 * Only the tickets the reader may view are listed and counted; with none
 * left, nothing renders.
 */
#[Source(
  id: 'bb_ticket_child_tickets',
  label: new TranslatableMarkup('[bakers.build] Ticket child tickets'),
  description: new TranslatableMarkup("The ticket's sub-tickets with progress, or a deployment's tickets."),
  prop_types: ['slot'],
)]
final class BbTicketChildTicketsSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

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
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['route', 'user'], 'tags' => ['bb_ticket_list']]];
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if (!$ticket instanceof BbTicketInterface) {
      return $build;
    }
    $cache = CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($ticket);
    $ship = mb_strtolower((string) $ticket->get('ticket_type')->entity?->label()) === 'ship';
    $children = [];
    foreach ($ticket->get($ship ? 'referenced_tickets' : 'sub_tickets')->referencedEntities() as $child) {
      $access = $child->access('view', NULL, TRUE);
      $cache->addCacheableDependency($access);
      if ($access->isAllowed() && $child instanceof BbTicketInterface) {
        $children[] = $child;
      }
    }
    if ($children !== []) {
      $done = count(array_filter($children, static fn(BbTicketInterface $child): bool => $child->getState()->getId() === 'done'));
      $view = $this->entityTypeManager->getViewBuilder('bb_ticket');
      $build += [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
        '#slots' => [
          'heading' => ['#plain_text' => $ship ? (string) $this->t('Tickets in this deployment') : (string) $this->t('Sub-tickets')],
          'actions' => $ship ? [] : [
            '#plain_text' => (string) $this->t('@done of @total done', ['@done' => $done, '@total' => count($children)]),
          ],
          'content' => [
            ...array_map(static fn(BbTicketInterface $child): array => $view->view($child, 'list_item_compact'), $children),
            ...($ship ? [] : [BbSubTicketsLink::link($ticket)]),
          ],
        ],
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

}
