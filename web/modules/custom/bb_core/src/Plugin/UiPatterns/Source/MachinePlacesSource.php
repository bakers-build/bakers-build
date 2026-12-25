<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The places of a machine and the tickets that hold them.
 *
 * Tickets the viewer may not see are only counted.
 */
#[Source(
  id: 'bb_machine_places',
  label: new TranslatableMarkup('[bakers.build] Machine places'),
  description: new TranslatableMarkup('How many of its places a machine has given away, and to which tickets.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_machine', label: new TranslatableMarkup('Machine'), required: TRUE),
  ],
)]
final class MachinePlacesSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * Counts the tickets the viewer may see.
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
    $machine = $this->getContextValue('entity');
    if (!$machine instanceof BbMachineInterface || $machine->isNew() || !$machine->access('view')) {
      return [];
    }
    $taken = $machine->getTicketsTaken();
    $visible = (int) $this->entityTypeManager->getStorage('bb_ticket')->getQuery()
      ->accessCheck(TRUE)
      ->condition('place_machine', $machine->id())
      ->count()
      ->execute();
    $build = [
      'count' => [
        '#plain_text' => $this->t('@taken of @max places taken', [
          '@taken' => $taken,
          '@max' => $machine->getMaxParallel(),
        ]),
      ],
    ];
    if ($visible > 0) {
      $build['tickets'] = [
        '#type' => 'view',
        '#name' => 'conductor_tickets',
        '#display_id' => 'machine_places',
        '#arguments' => [$machine->id()],
      ];
    }
    if ($taken > $visible) {
      $build['hidden'] = [
        '#plain_text' => $this->formatPlural(
          $taken - $visible,
          '1 more ticket you may not see',
          '@count more tickets you may not see',
        ),
      ];
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function alterComponent(array $element): array {
    $element = parent::alterComponent($element);
    // Per viewer, and it changes with every claim.
    CacheableMetadata::createFromRenderArray($element)
      ->setCacheMaxAge(0)
      ->applyTo($element);
    return $element;
  }

}
