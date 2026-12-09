<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Template\Attribute;
use Drupal\bb_addon\AddonOverlayUrls;
use Drupal\bb_addon\AddonRepository;
use Drupal\bb_addon\AddonSlots;
use Drupal\bb_addon\Island\AddonsIslandHost;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\island\IslandInterface;
use Drupal\island\IslandPluginManagerInterface;
use Drupal\island\IslandWrapper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The ticket's Addons card: a tab per addon, then the selected panel.
 *
 * One card per extension point (slot) showing the addons declaring it, e.g.
 * below Reviews for the Overview slot, and a copy with every addon in the
 * More → Addons dialog (`placement=dialog`). Each non-Overview card gets its
 * own DOM ids. No "Addons" wording in the rendered card. A tab switch
 * re-fetches this same card as a fragment and swaps it whole, so the active
 * tab and the panel update together.
 */
final class TicketAddonsController implements ContainerInjectionInterface {

  /**
   * The DOM id a tab switch selects and swaps.
   */
  public const CARD_ID = 'bakers-addons-card';

  public function __construct(
    private readonly AddonRepository $repository,
    private readonly IslandPluginManagerInterface $islandManager,
    private readonly AddonsIslandHost $host,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bb_addon.repository'),
      $container->get('plugin.manager.island'),
      $container->get('bb_addon.island_host'),
      $container->get('request_stack'),
    );
  }

  /**
   * Allows the card only for a ticket whose runner runs an addon.
   */
  public function access(BbTicketInterface $bb_ticket): AccessResultInterface {
    return AccessResult::allowedIf($this->repository->forTicket($bb_ticket) !== [])
      ->addCacheableDependency($bb_ticket)
      ->addCacheTags(['bb_addon_list']);
  }

  /**
   * Renders the card for the request's `placement`.
   *
   * `placement` is `dialog` (every addon) or a slot name; absent or unknown
   * means the Overview slot, today's inline card.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $bb_ticket
   *   The ticket.
   * @param string $addon_name
   *   The selected addon; empty for the first.
   *
   * @return array<string, mixed>
   *   The render array, or empty when the placement shows no addon.
   */
  public function overlay(BbTicketInterface $bb_ticket, string $addon_name = ''): array {
    $placement = (string) $this->requestStack->getCurrentRequest()?->query->get('placement');
    return $this->card($bb_ticket, isset(AddonsIslandHost::PLACEMENTS[$placement]) ? $placement : AddonSlots::OVERVIEW_SIDEBAR, $addon_name);
  }

  /**
   * Renders the card of one placement.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $bb_ticket
   *   The ticket.
   * @param string $placement
   *   The placement: `dialog` or a slot, a key of AddonsIslandHost::PLACEMENTS.
   * @param string $addon_name
   *   The selected addon; empty for the first.
   *
   * @return array<string, mixed>
   *   The render array, or empty when the placement shows no addon.
   */
  public function card(BbTicketInterface $bb_ticket, string $placement, string $addon_name = ''): array {
    $addons = $this->repository->forTicket($bb_ticket);
    if ($placement !== AddonOverlayUrls::DIALOG) {
      $addons = AddonSlots::inSlot($addons, $placement);
    }
    if ($addons === []) {
      return ['#cache' => ['max-age' => 0]];
    }
    $current = $addon_name === '' ? array_key_first($addons) : $addon_name;
    if (!isset($addons[$current])) {
      throw new NotFoundHttpException();
    }
    // shortcut: the inline card can be stale after a dialog send; add an htmx
    // event if reviewers report it.
    $panelId = AddonsIslandHost::PLACEMENTS[$placement];
    $cardId = self::CARD_ID . AddonsIslandHost::idSuffix($panelId);
    $tabs = $this->tabs($bb_ticket, $addons, $current, $cardId, $placement);
    $island = $this->islandManager->createInstance(AddonsIslandHost::PANEL, [
      'contexts' => [
        'host' => $this->host,
        'placement_id' => $panelId,
      ],
    ]);
    assert($island instanceof IslandInterface);
    $panel = IslandWrapper::wrap(
      $island->getHtmlId(AddonsIslandHost::HOST_ID),
      $island->build(['ticket' => $bb_ticket, 'addon' => $addons[$current]]),
    );
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:surface_card',
      '#props' => [
        'attributes' => new Attribute(['id' => $cardId, 'data-addons-card' => '']),
      ],
      '#slots' => [
        'header' => count($addons) > 1 ? $tabs : [],
        'content' => $panel,
      ],
      '#attached' => ['library' => ['island/base']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * The tab strip: one tab per addon, a fragment-swap link to this same card.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $bb_ticket
   *   The ticket.
   * @param array<string, \Drupal\bb_addon\Entity\BbAddonInterface> $addons
   *   The card's addons, keyed by name.
   * @param string $current
   *   The selected addon's name.
   * @param string $cardId
   *   The DOM id of the card the tabs swap.
   * @param string $placement
   *   The placement: `dialog` or the slot the card renders.
   *
   * @return array<string, mixed>
   *   The `tabs` component.
   */
  private function tabs(BbTicketInterface $bb_ticket, array $addons, string $current, string $cardId, string $placement): array {
    $items = [];
    foreach ($addons as $name => $addon) {
      $url = AddonOverlayUrls::slotOverlay($bb_ticket, $placement, $name);
      $items[] = [
        '#type' => 'link',
        '#title' => $addon->label(),
        '#url' => $url,
        '#attributes' => AddonOverlayUrls::cardAttributes($url, $cardId),
        '#attached' => ['library' => ['core/drupal.htmx']],
      ];
    }
    $tabItems = [];
    foreach ($items as $i => $link) {
      $tabItems[] = [
        '#type' => 'component',
        '#component' => 'bb_theme:tab',
        '#props' => ['active' => array_keys($addons)[$i] === $current],
        '#slots' => ['link' => $link],
      ];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:tabs',
      '#slots' => ['tab_items' => $tabItems],
    ];
  }

}
