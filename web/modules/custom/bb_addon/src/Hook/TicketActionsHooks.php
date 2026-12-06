<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_addon\AddonOverlayUrls;
use Drupal\bb_addon\AddonRepository;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Offers the ticket's addons from its header's More menu.
 */
final class TicketActionsHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hook.
   */
  public function __construct(private AddonRepository $repository) {}

  /**
   * Implements hook_bb_ticket_actions_alter().
   *
   * Addons, when the ticket's runner runs any: the addons card in the
   * overlay, its own page without JavaScript; every viewer may open it.
   *
   * @param array<int, array<string, mixed>> $items
   *   The `action_menu` items.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   The menu's cacheability.
   */
  #[Hook('bb_ticket_actions_alter')]
  public function ticketActionsAlter(array &$items, BbTicketInterface $ticket, CacheableMetadata $cache): void {
    $cache->addCacheTags(['bb_addon_list']);
    if ($this->repository->forTicket($ticket) !== []) {
      $items[] = [
        'label' => (string) $this->t('Addons'),
        'url' => AddonOverlayUrls::overlay($ticket)->toString(),
        'attributes' => AddonOverlayUrls::dialogAttributes($ticket),
      ];
    }
  }

}
