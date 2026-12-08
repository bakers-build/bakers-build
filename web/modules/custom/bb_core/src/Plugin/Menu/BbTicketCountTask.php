<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\Menu;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\LocalTaskDefault;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A ticket tab that shows how many rows the reader may view beside its title.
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
    );
  }

  /**
   * {@inheritdoc}
   *
   * The count rides along as the `bb_count` link option; the tab template
   * sets it apart from the title.
   */
  public function getOptions(RouteMatchInterface $route_match): array {
    $options = parent::getOptions($route_match);
    $ticket = $route_match->getParameter('bb_ticket');
    if ($ticket instanceof BbTicketInterface) {
      $count = $this->count((int) $ticket->id());
      if ($count > 0) {
        $options['bb_count'] = $count;
      }
    }
    return $options;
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
