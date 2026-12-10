<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\UiPatterns\Source;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Access\BbWorkspaceReadScope;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Navigation\AccountWorkspaceContext;
use Drupal\bb_core\Plugin\Field\FieldFormatter\EntityImageTrait;
use Drupal\bb_core\Plugin\Menu\AmbientScopedMenuLinkInterface;
use Drupal\bb_core\Profile\Profiles;
use Drupal\ui_patterns\Attribute\Source;
use Drupal\ui_patterns\Plugin\UiPatterns\Source\MenuSource;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\ui_patterns\SourcePluginManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The ui_patterns `menu` source, shaped for `bb_theme:nav`.
 *
 * Differences from contrib's `MenuSource`:
 * - links implementing `AmbientScopedMenuLinkInterface` are access-checked by
 *   their request context before core generates their URL;
 * - an item is current when its URL is the current page's URL, or when the
 *   current route is listed in the link's `active_routes` option and no child
 *   is; only that item is `current`, its ancestors are `in_active_trail`;
 * - the item shape is nav's (`icon`, `heading`, `open`, `mark`, `action`,
 *   `full_page`, `at_end` come from link options);
 * - a link with the option `bb_children: teams` gets the ambient
 *   workspace's teams as children and the team create action, both resolved
 *   per request. Teams are not menu links;
 * - a link with the option `bb_children: favorites` gets the account's
 *   favorite projects of the ambient workspace appended to its children; a
 *   child linking to a favorite's Tickets is dropped for that one.
 *
 * ponytail: the ambient access step only runs here. Another renderer of these
 * menus (e.g. `system_menu_block`) would show headings and `<nolink>` rows.
 */
#[Source(
  id: 'bb_menu',
  label: new TranslatableMarkup('[bakers.build] Ambient menu'),
  description: new TranslatableMarkup('A menu with request-context links, shaped for the navigation rail.'),
  prop_types: ['links'],
)]
final class BbMenuSource extends MenuSource {

  use EntityImageTrait;

  /**
   * Resolves the route workspace or the validated profile origin.
   */
  protected AccountWorkspaceContext $workspaceContext;

  /**
   * Builds the team create action.
   */
  protected SourcePluginManager $sourceManager;

  /**
   * Finds the account's favorites.
   */
  protected Profiles $profiles;

  /**
   * The account whose favorites are listed.
   */
  protected AccountInterface $currentUser;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $plugin = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    assert($plugin instanceof self);
    $plugin->workspaceContext = $container->get(AccountWorkspaceContext::class);
    $plugin->sourceManager = $container->get('plugin.manager.ui_patterns_source');
    $plugin->profiles = $container->get(Profiles::class);
    $plugin->currentUser = $container->get('current_user');
    return $plugin;
  }

  /**
   * {@inheritdoc}
   */
  public function getPropValue(): mixed {
    $menu_id = $this->getSetting('menu');
    if (!$menu_id) {
      return [];
    }
    $level = (int) ($this->getSetting('level') ?: 1);
    $depth = (int) $this->getSetting('depth');
    $parameters = (new MenuTreeParameters())->setMinDepth($level);
    if ($depth > 0) {
      $parameters->setMaxDepth(min($level + $depth - 1, $this->menuLinkTree->maxDepth()));
    }
    $tree = $this->menuLinkTree->load($menu_id, $parameters);
    $tree = $this->menuLinkTree->transform(self::applyAmbientAccess($tree), [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ]);
    $built = $this->menuLinkTree->build($tree);
    return $this->navItems($built['#items'] ?? [], $this->currentUrl());
  }

  /**
   * {@inheritdoc}
   *
   * Contrib calls this on its own instance before `getPropValue()`, so every
   * cache term is declared here rather than taken from the built tree.
   */
  public function alterComponent(array $element): array {
    $element = parent::alterComponent($element);
    $menu_id = $this->getSetting('menu');
    if ($menu_id) {
      $element = $this->addMenuCacheTags($element, [$menu_id]);
    }
    $action = $this->teamCreateAction();
    $element['#attached']['library'] = array_merge($element['#attached']['library'] ?? [], $action['#attached']['library'] ?? []);
    $cache = CacheableMetadata::createFromRenderArray($element)
      ->merge(CacheableMetadata::createFromRenderArray($action))
      // Team rows come from an access-checked query, and link access depends
      // on permissions and memberships.
      ->addCacheTags(['bb_team_list', 'og_membership_list', 'bb_profile_list', 'bb_project_list'])
      // Team and favorite marks carry absolute `avatar` derivative URLs; an
      // image change saves its entity, which the list tags above cover.
      ->addCacheTags(['config:image.style.avatar'])
      ->addCacheContexts(['user', 'user.permissions', 'route', 'url.site']);
    $this->workspaceContext->resolve($cache);
    $cache->applyTo($element);
    return $element;
  }

  /**
   * Sets the request-context access of ambient links before core checks.
   *
   * @param \Drupal\Core\Menu\MenuLinkTreeElement[] $tree
   *   The loaded tree.
   *
   * @return \Drupal\Core\Menu\MenuLinkTreeElement[]
   *   The same tree; core's `checkAccess` keeps an access result already set.
   */
  private static function applyAmbientAccess(array $tree): array {
    foreach ($tree as $element) {
      if ($element->link instanceof AmbientScopedMenuLinkInterface) {
        $element->access = $element->link->ambientAccess();
      }
      if ($element->subtree && ($element->access === NULL || $element->access->isAllowed())) {
        $element->subtree = self::applyAmbientAccess($element->subtree);
      }
    }
    return $tree;
  }

  /**
   * Converts one level of `#items` to `bb_theme:nav` items.
   *
   * @param array<string, mixed> $items
   *   `MenuLinkTree::build()`'s `#items`.
   * @param string|null $here
   *   The current page's URL, NULL when it cannot be generated.
   *
   * @return array<int, array<string, mixed>>
   *   Link items in the `links` vocabulary.
   */
  private function navItems(array $items, ?string $here): array {
    $route_name = $this->routeMatch->getRouteName();
    $result = [];
    foreach ($items as $element) {
      $options = $element['original_link']->getOptions();
      $on_active_route = FALSE;
      $entry = [
        'title' => (string) $element['title'],
        'icon' => $options['icon'] ?? NULL,
        'current' => FALSE,
        'in_active_trail' => FALSE,
        'below' => $this->navItems($element['below'] ?? [], $here),
      ];
      if (!empty($options['heading'])) {
        $entry['heading'] = TRUE;
        $entry['open'] = !empty($options['open']);
      }
      if (empty($options['heading'])) {
        $entry['url'] = $element['url']->toString();
        $entry['current'] = $entry['url'] === $here;
        $on_active_route = in_array($route_name, $options['active_routes'] ?? [], TRUE);
      }
      foreach (['mark', 'full_page', 'at_end'] as $key) {
        if (!empty($options[$key])) {
          $entry[$key] = $options[$key];
        }
      }
      $entry = $this->withRequestChildren($entry, $options['bb_children'] ?? NULL);
      if ($entry === NULL) {
        continue;
      }
      $result[] = self::markTrail($entry, $on_active_route);
    }
    return $result;
  }

  /**
   * Sets an item's trail from its children.
   *
   * A route of the link's section makes it current unless a child is the page
   * itself; a parent of the current entry is in the trail, so its panel opens.
   *
   * @param array<string, mixed> $entry
   *   The nav item.
   * @param bool $on_active_route
   *   Whether the current route is one of the link's `active_routes`.
   *
   * @return array<string, mixed>
   *   The item.
   */
  private static function markTrail(array $entry, bool $on_active_route): array {
    $below_in_trail = in_array(TRUE, array_column($entry['below'], 'in_active_trail'), TRUE);
    $entry['current'] = $entry['current'] || ($on_active_route && !$below_in_trail);
    $entry['in_active_trail'] = $entry['current'] || $below_in_trail || $on_active_route;
    return $entry;
  }

  /**
   * Adds the per-request children a `bb_children` option names.
   *
   * @param array<string, mixed> $entry
   *   The nav item.
   * @param string|null $kind
   *   `teams`, `favorites` or NULL.
   *
   * @return array<string, mixed>|null
   *   The item, or NULL when it has nothing to show.
   */
  private function withRequestChildren(array $entry, ?string $kind): ?array {
    if ($kind === 'favorites') {
      $favorites = $this->favoriteItems();
      // One link per destination, so one Tickets entry is current.
      $taken = array_column(array_merge(...array_column($favorites, 'below')), 'url');
      $own = array_filter($entry['below'], static fn (array $child): bool => !in_array($child['url'] ?? NULL, $taken, TRUE));
      $entry['below'] = array_merge(array_values($own), $favorites);
      return $entry;
    }
    if ($kind !== 'teams') {
      return $entry;
    }
    $entry['below'] = array_merge($entry['below'], $this->teamItems());
    $action = $this->teamCreateAction();
    if (isset($action['#props'])) {
      $entry['action'] = $action['#props'] + ['icon' => 'plus'];
      return $entry;
    }
    return $entry['below'] === [] ? NULL : $entry;
  }

  /**
   * One item per team of the ambient workspace, in label order.
   *
   * @return array<int, array<string, mixed>>
   *   Link items in the `links` vocabulary.
   */
  private function teamItems(): array {
    $workspace = $this->workspaceContext->resolve(new CacheableMetadata());
    if (!$workspace instanceof BbWorkspaceInterface) {
      // Without an ambient workspace, listing teams would disclose every
      // tenant's.
      return [];
    }
    $current = $this->routeMatch->getParameter('bb_team');
    $current_id = $current instanceof BbTeamInterface ? (int) $current->id() : NULL;
    $storage = $this->entityTypeManager->getStorage('bb_team');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('workspace_id', $workspace->id())
      ->sort('name')
      ->execute();
    $items = [];
    foreach ($storage->loadMultiple($ids) as $team) {
      if (!$team instanceof BbTeamInterface) {
        continue;
      }
      $items[] = [
        'title' => (string) $team->label(),
        'url' => $team->toUrl()->toString(),
        'current' => (int) $team->id() === $current_id,
        'in_active_trail' => (int) $team->id() === $current_id,
        'mark' => [
          'initials' => self::markInitials((string) $team->label()),
          'color' => self::markColor((int) $team->id()),
          'picture' => $this->entityImageUrl($team, new CacheableMetadata(), $this->entityTypeManager),
        ],
        'below' => [],
      ];
    }
    return $items;
  }

  /**
   * One item per viewable favorite project of the ambient workspace, by label.
   *
   * @return array<int, array<string, mixed>>
   *   Link items in the `links` vocabulary.
   */
  private function favoriteItems(): array {
    $workspace = $this->workspaceContext->resolve(new CacheableMetadata());
    if (!$workspace instanceof BbWorkspaceInterface) {
      return [];
    }
    $ids = $this->profiles->forAccount((int) $this->currentUser->id(), (int) $workspace->id())->favoriteProjectIds();
    if ($ids === []) {
      return [];
    }
    [$current_id, $on_tickets] = $this->pageProject();
    $storage = $this->entityTypeManager->getStorage('bb_project');
    // Deleted, foreign and no longer viewable projects drop out here.
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('id', $ids, 'IN')
      ->condition(BbWorkspaceReadScope::PROJECT_WORKSPACE_CONDITION, $workspace->id())
      ->sort('name')
      ->execute();
    $items = [];
    foreach ($storage->loadMultiple($ids) as $project) {
      if (!$project instanceof BbProjectInterface || !$project->access('view')) {
        continue;
      }
      $is_current = (int) $project->id() === $current_id;
      $items[] = [
        'title' => (string) $project->label(),
        'url' => $project->toUrl()->toString(),
        'current' => $is_current && !$on_tickets,
        'in_active_trail' => $is_current,
        'mark' => [
          'initials' => self::markInitials((string) $project->label()),
          'color' => self::markColor((int) $project->id()),
          'picture' => $this->entityImageUrl($project, new CacheableMetadata(), $this->entityTypeManager),
        ],
        // The Tickets route applies the same bb_project.view check.
        'below' => [
          [
            'title' => (string) $this->t('Tickets'),
            'url' => Url::fromRoute('view.tickets.project_tickets', [
              'bb_workspace' => $workspace->getSlug(),
              // The request's own form (id, UUID or key), as
              // `bb_core.rail.project_tickets` uses it, so the dedupe in
              // `withRequestChildren()` matches.
              'bb_project' => $is_current ? ($this->routeMatch->getRawParameter('bb_project') ?? $project->id()) : $project->id(),
            ])->toString(),
            'icon' => 'ticket',
            'current' => $is_current && $on_tickets,
            'in_active_trail' => $is_current && $on_tickets,
            'below' => [],
          ],
        ],
      ];
    }
    return $items;
  }

  /**
   * The project the page belongs to, and whether it is one of its Tickets.
   *
   * A ticket is a page of its project's Tickets.
   *
   * @return array{0: int|null, 1: bool}
   *   The project id, NULL off a project, and whether the page is Tickets.
   */
  private function pageProject(): array {
    $route = $this->routeMatch->getRouteName();
    $ticket = $this->routeMatch->getParameter('bb_ticket');
    if ($route === 'entity.bb_ticket.canonical' && $ticket instanceof BbTicketInterface) {
      return [$ticket->getProjectId(), TRUE];
    }
    $project = $this->routeMatch->getParameter('bb_project');
    $id = $project instanceof BbProjectInterface ? (int) $project->id() : NULL;
    return [$id, $route === 'view.tickets.project_tickets'];
  }

  /**
   * The team create action's props and render dependencies.
   *
   * @return array<string, mixed>
   *   The create action, or cache metadata alone when forbidden.
   */
  private function teamCreateAction(): array {
    $source = $this->sourceManager->createInstance('bb_create_action', SourcePluginBase::buildConfiguration('actions', ['type' => 'object'], ['source' => ['action' => 'bb_core.create.team']], []));
    assert($source instanceof SourcePluginBase);
    $build = $source->getPropValue();
    return ($build['bb_core.create.team'] ?? []) + ['#cache' => $build['#cache']];
  }

  /**
   * The current page's URL, as links generate it.
   */
  private function currentUrl(): ?string {
    if ($this->routeMatch->getRouteName() === NULL) {
      return NULL;
    }
    try {
      return Url::fromRoute('<current>')->toString();
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  /**
   * The first letter of each of the first two words of a team name.
   */
  private static function markInitials(string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $letters = array_map(
      static fn (string $part): string => mb_strtoupper(mb_substr($part, 0, 1)),
      $parts,
    );
    return implode('', array_slice($letters, 0, 2));
  }

  /**
   * One of the `person` colour keys, derived from the team id.
   */
  private static function markColor(int $id): string {
    $colors = ['running', 'attention', 'unassigned', 'lease', 'offline'];
    return $colors[$id % count($colors)];
  }

}
