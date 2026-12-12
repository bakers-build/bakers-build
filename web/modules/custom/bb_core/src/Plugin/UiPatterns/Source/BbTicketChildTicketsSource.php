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
    $children = $this->viewableChildren($ticket, $ship ? 'referenced_tickets' : 'sub_tickets', $cache);
    if ($children !== []) {
      $build += $ship ? $this->deploymentZone($children) : $this->subTicketsZone($ticket, $children);
    }
    $cache->applyTo($build);
    return $build;
  }

  /**
   * The tickets of a reference field the reader may view.
   *
   * @return list<\Drupal\bb_core\Entity\BbTicketInterface>
   *   The viewable tickets, in field order.
   */
  private function viewableChildren(BbTicketInterface $ticket, string $field, CacheableMetadata $cache): array {
    $children = [];
    foreach ($ticket->get($field)->referencedEntities() as $child) {
      $access = $child->access('view', NULL, TRUE);
      $cache->addCacheableDependency($access);
      if ($access->isAllowed() && $child instanceof BbTicketInterface) {
        $children[] = $child;
      }
    }
    return $children;
  }

  /**
   * A deployment's tickets as chips, with how many shipped.
   *
   * @param list<\Drupal\bb_core\Entity\BbTicketInterface> $children
   *   The viewable carried tickets.
   *
   * @return array<string, mixed>
   *   The zone render array.
   */
  private function deploymentZone(array $children): array {
    $ids = self::ids($children);
    $progress = $this->t('@done of @total deployed', [
      '@done' => count($this->deployments->deployedAmong($ids)),
      '@total' => count($ids),
    ]);
    return self::zone((string) $this->t('Tickets in this deployment'), (string) $progress, [$this->inspectorRows->ticketChips($children)]);
  }

  /**
   * The sub-tickets as the list's table, with how many are done.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The parent ticket.
   * @param list<\Drupal\bb_core\Entity\BbTicketInterface> $children
   *   The viewable sub-tickets.
   *
   * @return array<string, mixed>
   *   The zone render array.
   */
  private function subTicketsZone(BbTicketInterface $ticket, array $children): array {
    $ids = self::ids($children);
    $progress = $this->t('@done of @total done', [
      '@done' => count(array_filter($children, static fn(BbTicketInterface $child): bool => $child->getState()->getId() === 'done')),
      '@total' => count($ids),
    ]);
    $table = [
      '#type' => 'view',
      '#name' => 'ticket_relations',
      '#display_id' => 'child_tickets',
      '#arguments' => [implode('+', $ids)],
    ];
    return self::zone((string) $this->t('Sub-tickets'), (string) $progress, [$table, BbSubTicketsLink::link($ticket)]);
  }

  /**
   * The ids of tickets.
   *
   * @param list<\Drupal\bb_core\Entity\BbTicketInterface> $tickets
   *   The tickets.
   *
   * @return list<int>
   *   Their ids.
   */
  private static function ids(array $tickets): array {
    return array_map(static fn(BbTicketInterface $ticket): int => (int) $ticket->id(), $tickets);
  }

  /**
   * A zone with a heading, a progress text and content.
   *
   * @param string $heading
   *   The heading.
   * @param string $progress
   *   The progress text beside it.
   * @param list<array<string, mixed>> $content
   *   The content render arrays.
   *
   * @return array<string, mixed>
   *   The zone render array.
   */
  private static function zone(string $heading, string $progress, array $content): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#props' => ['inset' => 'none', 'gap' => 'sm', 'columns' => 1],
      '#slots' => [
        'heading' => ['#plain_text' => $heading],
        'actions' => ['#plain_text' => $progress],
        'content' => $content,
      ],
    ];
  }

}
