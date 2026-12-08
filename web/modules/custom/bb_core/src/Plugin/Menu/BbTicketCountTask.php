<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Menu;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\LocalTaskDefault;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A ticket tab whose title carries how many rows the reader may view.
 *
 * The definition names what to count under `bb_count`: an `entity_type` with
 * a `ticket_id` field and optional equality `conditions`, the same ones its
 * tab's view filters on, so the number equals the rows that tab lists.
 */
final class BbTicketCountTask extends LocalTaskDefault implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RouteMatchInterface $routeMatch,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('current_route_match'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getTitle(?Request $request = NULL): string {
    $title = parent::getTitle($request);
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if (!$ticket instanceof BbTicketInterface) {
      return $title;
    }
    $count = $this->count((int) $ticket->id());
    return $count > 0 ? $title . ' ' . $count : $title;
  }

  /**
   * Counts the rows of the configured type on a ticket, with access.
   */
  public function count(int $ticket_id): int {
    $definition = $this->countDefinition();
    $query = $this->entityTypeManager->getStorage($definition['entity_type'])->getQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket_id);
    foreach ($definition['conditions'] ?? [] as $field => $value) {
      $query->condition($field, $value);
    }
    return (int) $query->count()->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return [$this->countDefinition()['entity_type'] . '_list'];
  }

  /**
   * What to count, from the definition's `bb_count`.
   *
   * @return array{entity_type: string, conditions?: array<string, mixed>}
   *   The entity type and its equality conditions.
   */
  private function countDefinition(): array {
    $definition = is_array($this->pluginDefinition) ? $this->pluginDefinition : [];
    return $definition['bb_count'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return ['route', 'user'];
  }

}
