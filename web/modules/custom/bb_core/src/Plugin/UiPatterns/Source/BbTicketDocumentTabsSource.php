<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketDocuments;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Documents filter: one position per document kind the ticket has.
 *
 * Positions are links, so the filter works without JavaScript.
 */
#[Source(
  id: 'bb_ticket_document_tabs',
  label: new TranslatableMarkup('[bakers.build] Ticket document kinds'),
  description: new TranslatableMarkup('A filter with one position per document kind the ticket has.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: TRUE),
  ],
)]
final class BbTicketDocumentTabsSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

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
    $kinds = $this->documents->kinds($ticket->id());
    if ($kinds === []) {
      return $build;
    }
    $active = $this->documents->active($ticket->id());
    $labels = TicketDocuments::labels();
    $items = [];
    foreach ($kinds as $kind) {
      $items[] = [
        'label' => (string) $labels[$kind],
        'url' => Url::fromRoute('<current>', [], ['query' => [TicketDocuments::PARAMETER => $kind]])->toString(),
        'active' => $kind === $active,
      ];
    }
    return $build + [
      '#type' => 'component',
      '#component' => 'bb_theme:segmented_control',
      '#props' => [
        'label' => (string) new TranslatableMarkup('Document'),
        'items' => $items,
      ],
    ];
  }

}
