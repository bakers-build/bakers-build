<?php

declare(strict_types=1);

namespace Drupal\bb_addon;

use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * The Addons overlay's addresses and its opening htmx attributes.
 */
final class AddonOverlayUrls {

  /**
   * The query value that renders the dialog copy of the card.
   */
  public const DIALOG = 'dialog';

  /**
   * The overlay of one addon (or the first) as a plain page.
   */
  public static function overlay(BbTicketInterface $ticket, string $addon = ''): Url {
    return Url::fromRoute('bb_addon.overlay', $ticket->toUrl()->getRouteParameters() + ['addon_name' => $addon]);
  }

  /**
   * The overlay for the dialog copy of the card.
   *
   * `placement=dialog` makes its tabs, poll and sends reach the dialog card,
   * never the inline one below Reviews.
   */
  public static function dialogOverlay(BbTicketInterface $ticket, string $addon = ''): Url {
    return self::slotOverlay($ticket, self::DIALOG, $addon);
  }

  /**
   * The overlay for the card of one slot (or `dialog`).
   *
   * The Overview card keeps today's URL without `placement`.
   */
  public static function slotOverlay(BbTicketInterface $ticket, string $slot, string $addon = ''): Url {
    $url = self::overlay($ticket, $addon);
    return $slot === AddonSlots::OVERVIEW_SIDEBAR ? $url : $url->setOption('query', ['placement' => $slot]);
  }

  /**
   * Opens the card in the overlay, as the header's other menu items do.
   *
   * @return array<string, string>
   *   The `data-hx-*` attributes.
   */
  public static function dialogAttributes(BbTicketInterface $ticket): array {
    $url = self::dialogOverlay($ticket);
    $url->setOption('query', $url->getOption('query') + ['_wrapper_format' => 'island_dialog']);
    $attributes = (new Htmx())->get($url)->target('#bakers-overlay')->select('dialog')->swap('innerHTML')
      ->getAttributes()->toArray();
    return array_map('strval', $attributes);
  }

  /**
   * Swaps the whole card in place on a tab switch.
   *
   * A tab switch re-fetches tabs and panel together, so the active tab and
   * the shown addon always agree (BB-661).
   *
   * Drupal core's `drupal_htmx` main-content-only wrapper format
   * (`onlyMainContent()`) strips the page chrome around the controller's
   * render array, the same mechanism the panel's own self-poll already uses.
   *
   * @return array<string, string>
   *   The `data-hx-*` attributes.
   */
  public static function cardAttributes(Url $url, string $cardId): array {
    $selector = '#' . $cardId;
    $attributes = (new Htmx())->get($url)
      ->onlyMainContent()->select($selector)->target($selector)->swap('outerHTML')
      ->getAttributes()->toArray();
    return array_map('strval', $attributes);
  }

}
