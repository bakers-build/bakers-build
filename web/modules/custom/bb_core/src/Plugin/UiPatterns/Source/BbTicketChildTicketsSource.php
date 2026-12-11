<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Deployment\DeploymentLookup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\views\area\BbSubTicketsLink;
use Drupal\bb_core\Ticket\TicketInspectorRows;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The route ticket's sub-tickets, or a deployment's tickets, as one zone.
 *
 * Sub-tickets are the project list's table with "N of M done"; a deployment's
 * tickets are linked identifier chips with "N of M deployed". Only the tickets
 * the reader may view are listed and counted; with none left, nothing renders.
 */
#[Source(
  id: 'bb_ticket_child_tickets',
  label: new TranslatableMarkup('[bakers.build] Ticket child tickets'),
  description: new TranslatableMarkup("The ticket's sub-tickets with progress, or a deployment's tickets."),
  prop_types: ['slot'],
)]
final class BbTicketChildTicketsSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Tells which carried tickets a closed deployment shipped.
   */
  protected DeploymentLookup $deployments;

  /**
   * Draws a deployment's tickets as linked chips.
   */
  protected TicketInspectorRows $inspectorRows;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->deployments = $container->get('bb_core.deployment_lookup');
    $instance->inspectorRows = $container->get('bb_core.ticket_inspector_rows');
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
      $ids = array_map(static fn(BbTicketInterface $child): int => (int) $child->id(), $children);
      $progress = $ship
        ? $this->t('@done of @total deployed', [
          '@done' => count($this->deployments->deployedAmong($ids)),
          '@total' => count($ids),
        ])
        : $this->t('@done of @total done', [
          '@done' => count(array_filter($children, static fn(BbTicketInterface $child): bool => $child->getState()->getId() === 'done')),
          '@total' => count($ids),
        ]);
      $list = $ship ? $this->inspectorRows->ticketChips($children) : [
        '#type' => 'view',
        '#name' => 'ticket_relations',
        '#display_id' => 'child_tickets',
        '#arguments' => [implode('+', $ids)],
      ];
      $build += [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
        '#slots' => [
          'heading' => ['#plain_text' => $ship ? (string) $this->t('Tickets in this deployment') : (string) $this->t('Sub-tickets')],
          'actions' => ['#plain_text' => (string) $progress],
          'content' => $ship ? [$list] : [$list, BbSubTicketsLink::link($ticket)],
        ],
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

}
