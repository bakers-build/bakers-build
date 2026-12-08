<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\bb_core\Controller\BbTicketDetailController;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Menu\LocalActionManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Form\BbRestartRunsForm;
use Drupal\bb_core\Ticket\TicketInterventions;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\SourcePluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ticket page's header actions: Edit, then the More menu.
 *
 * The menu holds the interventions: Restart runs and freezing, then the
 * ticket page's local actions (Addons), then Cancel ticket, destructive last.
 * AI agents drive the workflow; nothing here steps it. In the shell's page
 * header the ticket comes from the route, on the ticket page only.
 */
#[Source(
  id: 'bb_ticket_interventions',
  label: new TranslatableMarkup('[bakers.build] Ticket header actions'),
  description: new TranslatableMarkup('Edit, and a More menu with Restart runs, freeze, unfreeze and cancel ticket.'),
  prop_types: ['slot'],
  context_definitions: [
    'entity' => new EntityContextDefinition('entity:bb_ticket', label: new TranslatableMarkup('Ticket'), required: FALSE),
  ],
)]
final class BbTicketInterventionsSource extends SourcePluginBase implements ContainerFactoryPluginInterface {

  /**
   * The local actions, Addons among them.
   */
  protected LocalActionManagerInterface $localActions;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->localActions = $container->get('plugin.manager.menu.local_action');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $build = ['#cache' => ['contexts' => ['route']]];
    $ticket = $this->ticket();
    if ($ticket === NULL) {
      return $build;
    }
    $items = [];
    if (TicketInterventions::mayRestartTicket($ticket)) {
      $items[] = [
        'label' => (string) $this->t('Restart runs'),
        'url' => BbRestartRunsForm::confirmationUrl($ticket, FALSE)->toString(),
        'attributes' => BbRestartRunsForm::dialogAttributes($ticket)->toArray(),
      ];
    }
    if (TicketInterventions::mayUnfreeze($ticket)) {
      $items[] = $this->dialogItem(
        (string) $this->t('Unfreeze ticket'),
        TicketInterventions::freezeUrl($ticket, FALSE, FALSE),
        TicketInterventions::freezeUrl($ticket, FALSE, TRUE),
      );
    }
    elseif (TicketInterventions::mayFreeze($ticket)) {
      $items[] = $this->dialogItem(
        (string) $this->t('Freeze ticket'),
        TicketInterventions::freezeUrl($ticket, TRUE, FALSE),
        TicketInterventions::freezeUrl($ticket, TRUE, TRUE),
      );
    }
    $cache = new CacheableMetadata();
    array_push($items, ...$this->localActionItems($cache));
    if (TicketInterventions::mayCancelTicket($ticket)) {
      $items[] = $this->dialogItem(
        (string) $this->t('Cancel ticket'),
        TicketInterventions::confirmationUrl($ticket, NULL, FALSE),
        TicketInterventions::confirmationUrl($ticket, NULL, TRUE),
      );
    }
    $build['edit'] = $this->editButton($ticket);
    if ($items !== []) {
      $build['more'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:action_menu',
        // The dialogs' own libraries arrive too late for the first click.
        '#attached' => ['library' => ['core/drupal.htmx']],
        '#props' => [
          'label' => (string) $this->t('More actions for @ticket', ['@ticket' => $ticket->getIdentifier() ?: $ticket->label()]),
          'items' => $items,
        ],
      ];
    }
    CacheableMetadata::createFromRenderArray($build)
      ->merge($cache)
      ->addCacheableDependency($ticket)
      ->addCacheContexts(['user', 'url.path'])
      // Restart runs depends on the ticket's runs.
      ->addCacheTags(['og_membership_list', 'bb_run_list'])
      ->applyTo($build);
    return $build;
  }

  /**
   * The ticket page's local actions the visitor may open, as menu items.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects what the items depend on.
   *
   * @return list<array<string, mixed>>
   *   The `action_menu` items.
   */
  private function localActionItems(CacheableMetadata $cache): array {
    // Their route parameters come from the current route.
    if (!in_array($this->routeMatch->getRouteName(), BbTicketDetailController::PAGE_ROUTES, TRUE)) {
      return [];
    }
    $links = $this->localActions->getActionsForRoute('entity.bb_ticket.canonical');
    $cache->addCacheableDependency(CacheableMetadata::createFromRenderArray($links));
    $items = [];
    foreach (Element::children($links, TRUE) as $key) {
      $link = $links[$key];
      if (!$link['#access']->isAllowed()) {
        continue;
      }
      $items[] = [
        'label' => (string) $link['#link']['title'],
        'url' => $link['#link']['url']->toString(),
        'attributes' => $link['#link']['localized_options']['attributes'] ?? [],
      ];
    }
    return $items;
  }

  /**
   * Edit, for a visitor who may edit the ticket; a closed one is frozen.
   *
   * @return array<string, mixed>
   *   The button, or empty.
   */
  private function editButton(BbTicketInterface $ticket): array {
    $edit = $ticket->toUrl('edit-form');
    if (!$ticket->get('title')->access('edit') || !$edit->access()) {
      return [];
    }
    // The text fields open in the overlay; the page is the no-JS target.
    $item = $this->dialogItem(
      (string) $this->t('Edit'),
      $edit,
      $ticket->toUrl('edit-form', [
        'query' => [
          'destination' => $ticket->toUrl()->toString(),
          '_wrapper_format' => 'island_dialog',
        ],
      ]),
    );
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#attached' => ['library' => ['core/drupal.htmx']],
      '#props' => [
        'label' => $item['label'],
        'href' => $item['url'],
        'variant' => 'neutral',
        'attributes' => new Attribute($item['attributes']),
      ],
      '#slots' => [
        'icon' => [
          '#type' => 'component',
          '#component' => 'bb_theme:icon',
          '#props' => ['name' => 'pencil', 'size' => 'sm'],
        ],
      ],
    ];
  }

  /**
   * A menu item that opens its confirmation in the overlay.
   *
   * @param string $label
   *   The visible label.
   * @param \Drupal\Core\Url $page
   *   The confirmation as a plain page, the no-JavaScript target.
   * @param \Drupal\Core\Url $dialog
   *   The confirmation through the dialog wrapper format.
   *
   * @return array<string, mixed>
   *   The `action_menu` item.
   */
  private function dialogItem(string $label, Url $page, Url $dialog): array {
    // The create-trigger contract: the overlay is the target, and only the
    // answer's `dialog` element is swapped in.
    $attributes = (new Htmx())->get($dialog)->target('#bakers-overlay')->select('dialog')->swap('innerHTML')
      ->getAttributes();
    return [
      'label' => $label,
      'url' => $page->toString(),
      'attributes' => $attributes->toArray(),
    ];
  }

  /**
   * The ticket from the context, else the ticket page's own ticket.
   */
  private function ticket(): ?BbTicketInterface {
    try {
      $entity = $this->getContextValue('entity');
    }
    catch (\Exception) {
      $entity = NULL;
    }
    if (!$entity instanceof BbTicketInterface && in_array($this->routeMatch->getRouteName(), BbTicketDetailController::PAGE_ROUTES, TRUE)) {
      $entity = $this->routeMatch->getParameter('bb_ticket');
    }
    return $entity instanceof BbTicketInterface ? $entity : NULL;
  }

}
