<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\ReadyToTestLabel;
use Drupal\bb_core\Ticket\TicketLinkGroups;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * The route ticket's test report and preview links, as one link group.
 */
#[Source(
  id: 'bb_ticket_test_links',
  label: new TranslatableMarkup('[bakers.build] Ticket test links'),
  description: new TranslatableMarkup("The ticket's report and preview links, for its Testing tab."),
  prop_types: ['slot'],
)]
final class BbTicketTestLinksSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['route', 'user']]];
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if (!$ticket instanceof BbTicketInterface) {
      return $build;
    }
    $access = $ticket->get('links')->access('view', NULL, TRUE);
    // Links stay stored; they show only while the ticket is ready to test.
    $rows = $access->isAllowed() && ReadyToTestLabel::has($ticket) ? TicketLinkGroups::testLinks($ticket->get('links')->getValue()) : [];
    if ($rows !== []) {
      $build += [
        '#type' => 'component',
        '#component' => 'bb_theme:link-group',
        '#props' => ['label' => (string) $this->t('Test links'), 'links' => $rows],
      ];
    }
    CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($ticket)->addCacheableDependency($access)->applyTo($build);
    return $build;
  }

}
