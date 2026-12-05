<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketDocuments;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ticket's documents of the selected kind, through the Documents view.
 */
#[Source(
  id: 'bb_ticket_documents',
  label: new TranslatableMarkup('[bakers.build] Ticket documents of the selected kind'),
  description: new TranslatableMarkup('The newest documents of the kind the Documents filter selects.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketDocumentsSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The ticket's document kinds.
   */
  protected TicketDocuments $documents;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->documents = $container->get('bb_core.ticket_documents');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    try {
      $ticket = $this->getContextValue('entity');
    }
    catch (\Exception) {
      return [];
    }
    if (!$ticket instanceof BbTicketInterface || $ticket->isNew()) {
      return [];
    }
    $build = ['#cache' => ['contexts' => TicketDocuments::CACHE_CONTEXTS, 'tags' => ['bb_comment_list']]];
    $kind = $this->documents->active($ticket->id());
    if ($kind === NULL) {
      return $build;
    }
    return $build + [
      '#type' => 'view',
      '#name' => 'ticket_comments',
      '#display_id' => 'documents',
      '#arguments' => [$ticket->id(), $kind],
    ];
  }

}
