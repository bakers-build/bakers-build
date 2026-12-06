<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Menu;

use Drupal\Core\Menu\LocalActionDefault;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\bb_addon\AddonOverlayUrls;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Opens the ticket's Addons card in the overlay; its page without JavaScript.
 */
final class TicketAddonsAction extends LocalActionDefault {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The link options.
   */
  public function getOptions(RouteMatchInterface $route_match): array {
    $options = parent::getOptions($route_match);
    $ticket = $route_match->getParameter('bb_ticket');
    if ($ticket instanceof BbTicketInterface) {
      $options['attributes'] = AddonOverlayUrls::dialogAttributes($ticket) + ($options['attributes'] ?? []);
    }
    return $options;
  }

}
