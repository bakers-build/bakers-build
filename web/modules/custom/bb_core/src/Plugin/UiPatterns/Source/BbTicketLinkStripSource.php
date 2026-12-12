<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Controller\BbTicketDetailController;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\TicketLinkGroups;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;

/**
 * The ticket's links under its title: Code, then Context with the origin.
 */
#[Source(
  id: 'bb_ticket_link_strip',
  label: new TranslatableMarkup('[bakers.build] Ticket link strip'),
  description: new TranslatableMarkup("The ticket page's links as icon pills grouped Code and Context."),
  prop_types: ['slot'],
)]
final class BbTicketLinkStripSource extends SourcePluginBase {

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['route', 'user']]];
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if (!in_array($this->routeMatch->getRouteName(), BbTicketDetailController::PAGE_ROUTES, TRUE) || !$ticket instanceof BbTicketInterface) {
      return $build;
    }
    $cache = CacheableMetadata::createFromRenderArray($build)->addCacheableDependency($ticket);
    $links = $ticket->get('links')->access('view', NULL, TRUE);
    $origin = $ticket->get('origin')->access('view', NULL, TRUE);
    $cache->addCacheableDependency($links)->addCacheableDependency($origin);
    $groups = TicketLinkGroups::strip(
      $links->isAllowed() ? $ticket->get('links')->getValue() : [],
      $origin->isAllowed() ? trim((string) $ticket->get('origin')->value) : '',
    );
    if ($groups !== []) {
      $build += [
        '#type' => 'component',
        '#component' => 'bb_theme:link-strip',
        '#props' => ['groups' => $groups],
      ];
    }
    $cache->applyTo($build);
    return $build;
  }

}
