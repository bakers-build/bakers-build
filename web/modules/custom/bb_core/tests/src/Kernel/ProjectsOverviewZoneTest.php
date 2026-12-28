<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use Drupal\views\Plugin\views\cache\CachePluginBase;
use Drupal\views\Plugin\views\filter\InOperator;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The Projects zone on the group and team Overview, and their Projects tab.
 *
 * Renders the shipped `full` displays with the shipped projects view: the
 * zone comes first in `main`, shows the five newest readable projects as
 * Projects-list rows, links to the tab only when there are more, and vanishes
 * when nothing is readable.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ProjectsOverviewZoneTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ProjectsViewTestTrait;
  use ShippedDisplayTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'island', 'link', 'text', 'filter', 'markdown_easy', 'views',
    'block', 'path_alias',
    'better_exposed_filters', 'ui_patterns', 'ui_patterns_views',
    'ui_patterns_field', 'ui_patterns_field_formatters',
    'display_builder', 'display_builder_views', 'display_builder_entity_view',
    'bb_core',
  ];

  /**
   * Fixture entities by name.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $entities = [];

  /**
   * The workspace lead who reads every team project.
   */
  private UserInterface $reader;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_thread', 'bb_run',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user', 'views']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installOgScopeFixture();
    // User 1 bypasses every access check; consume that uid.
    $this->account('root');
    $stranger = $this->account('stranger');

    $workspace = $this->create('workspace', 'bb_workspace', ['name' => 'Acme', 'slug' => 'acme']);
    $group = $this->create('group', 'bb_group', ['name' => 'Platform', 'workspace_id' => $workspace->id()]);
    $other_group = $this->create('other_group', 'bb_group', ['name' => 'Other', 'workspace_id' => $workspace->id()]);
    $this->create('empty_group', 'bb_group', ['name' => 'Empty', 'workspace_id' => $workspace->id()]);
    $team = $this->create('team', 'bb_team', ['name' => 'Crew', 'workspace_id' => $workspace->id()]);
    $other_team = $this->create('other_team', 'bb_team', ['name' => 'Other crew', 'workspace_id' => $workspace->id()]);
    $this->create('empty_team', 'bb_team', ['name' => 'Empty crew', 'workspace_id' => $workspace->id()]);

    // Six readable projects, Project 1 the oldest.
    foreach (range(1, 6) as $n) {
      $this->create("p$n", 'bb_project', [
        'name' => "Project $n",
        'key' => "PR$n",
        'group_id' => $group->id(),
        'teams' => [$team->id()],
        'created' => 1700000000 + $n * 100,
      ]);
    }
    // Newest of all, but private to someone else: never listed.
    $this->create('secret', 'bb_project', [
      'name' => 'Secret project',
      'key' => 'SECRET',
      'group_id' => $group->id(),
      'owner_user_id' => $stranger->id(),
      'created' => 1700009000,
    ]);
    $this->create('foreign', 'bb_project', [
      'name' => 'Foreign project',
      'key' => 'FOREIGN',
      'group_id' => $other_group->id(),
      'teams' => [$other_team->id()],
      'created' => 1700008000,
    ]);

    $this->reader = $this->account('reader');
    $this->addMembership($workspace, $this->reader, ['lead']);

    $this->installShippedView('views.view.projects');
    foreach (['bb_group', 'bb_team'] as $type) {
      $this->installFullDisplay($type);
    }
    $this->container->get('router.builder')->rebuild();
    $this->container->get('account_switcher')->switchTo($this->reader);
  }

  /**
   * The two entity types that carry the zone and the tab.
   *
   * @return array<string, array{string, string}>
   *   The entity type and its fixture name, by label.
   */
  public static function owners(): array {
    return [
      'group' => ['bb_group', 'group'],
      'team' => ['bb_team', 'team'],
    ];
  }

  /**
   * The zone comes first in main, above Activities, with the five newest.
   */
  #[DataProvider('owners')]
  public function testZoneListsTheFiveNewestAboveActivities(string $type, string $name): void {
    $html = $this->renderFull($type, $name);
    $page = new Crawler($html);

    $headings = $page->filter('h2[data-zone-heading]')->each(static fn (Crawler $h): string => trim($h->text()));
    self::assertSame('Projects', $headings[0] ?? NULL, 'Projects is the first zone.');
    self::assertContains('Activities', $headings);

    $zone = $page->filter('section')->reduce(static fn (Crawler $s): bool => trim($s->filter('h2')->text('')) === 'Projects');
    self::assertCount(1, $zone);
    // Each row links its name to the project; the first row is the newest.
    $links = [];
    $zone->filter('[data-list-item] a')->each(static function (Crawler $a) use (&$links): void {
      $links[trim($a->text())] ??= $a->attr('href');
    });
    $names = array_values(array_filter(array_keys($links), static fn (string $text): bool => str_starts_with($text, 'Project ')));
    self::assertSame(['Project 6', 'Project 5', 'Project 4', 'Project 3', 'Project 2'], $names);
    self::assertSame($this->entities['p6']->toUrl()->toString(), $links['Project 6']);
    self::assertStringNotContainsString('Secret project', $html);
    self::assertStringNotContainsString('Foreign project', $html);

    $more = $zone->filter('a')->reduce(static fn (Crawler $a): bool => trim($a->text()) === 'All projects');
    self::assertCount(1, $more, 'More than five: a link to the tab.');
    self::assertStringEndsWith(
      '/acme/' . $this->segment($type) . '/' . $this->entities[$name]->id() . '/projects',
      (string) $more->attr('href'),
    );
  }

  /**
   * A later request served from the results cache still links to the tab.
   */
  #[DataProvider('owners')]
  public function testMoreSurvivesTheResultsCache(string $type, string $name): void {
    $display = $type === 'bb_group' ? 'group_projects' : 'team_projects';
    $run = function () use ($display, $name): ViewExecutable {
      $view = Views::getView('projects');
      self::assertNotNull($view);
      $view->setDisplay($display);
      $view->setArguments(['acme', (string) $this->entities[$name]->id()]);
      $view->preExecute();
      $view->build();
      return $view;
    };
    $first = $run();
    $first->execute();
    // Query placeholders are numbered per process, so a second request's cache
    // key is stored the way that request finds it.
    $cached = $run();
    $cached->result = $first->result;
    $cached->total_rows = $first->total_rows;
    $cache = $cached->display_handler->getPlugin('cache');
    self::assertInstanceOf(CachePluginBase::class, $cache);
    $cache->cacheSet('results');
    $cached->result = [];
    self::assertTrue($cache->cacheGet('results'), 'Served from the results cache.');
    $cached->execute();

    self::assertCount(5, $cached->result);
    self::assertTrue($cached->pager->hasMoreRecords(), 'More than five: a link to the tab.');
  }

  /**
   * Five or fewer readable projects: every row, no link.
   */
  #[DataProvider('owners')]
  public function testNoLinkWhenAllFit(string $type, string $name): void {
    $this->entities['p1']->delete();

    $zone = (new Crawler($this->renderFull($type, $name)))->filter('section')
      ->reduce(static fn (Crawler $s): bool => trim($s->filter('h2')->text('')) === 'Projects');

    self::assertCount(5, $zone->filter('[data-list-item]'));
    self::assertStringNotContainsString('All projects', $zone->html());
  }

  /**
   * Nothing readable: no zone at all, Activities comes first.
   */
  #[DataProvider('owners')]
  public function testNoZoneWithoutReadableProjects(string $type): void {
    $html = $this->renderFull($type, $type === 'bb_group' ? 'empty_group' : 'empty_team');

    $headings = (new Crawler($html))->filter('h2[data-zone-heading]')->each(static fn (Crawler $h): string => trim($h->text()));
    self::assertNotContains('Projects', $headings);
    self::assertSame('Activities', $headings[0] ?? NULL);
  }

  /**
   * The tab lists every readable project of its group or team, nothing else.
   */
  #[DataProvider('owners')]
  public function testTabListsAllReadableProjects(string $type, string $name): void {
    $display = $type === 'bb_group' ? 'group_projects_page' : 'team_projects_page';
    $route = $this->container->get('router.route_provider')->getRouteByName("view.projects.$display");
    self::assertSame('/_workspace/{bb_workspace}/' . $this->segment($type) . "/{{$type}}/projects", $route->getPath());

    $ids = $this->viewResultIds('projects', ['acme', (string) $this->entities[$name]->id()], $display);
    $expected = array_map(fn (int $n): string => (string) $this->entities["p$n"]->id(), range(1, 6));
    self::assertEqualsCanonicalizing($expected, $ids);
  }

  /**
   * An unknown group or team is not found.
   */
  #[DataProvider('owners')]
  public function testTabRefusesAnUnknownOwner(string $type): void {
    $display = $type === 'bb_group' ? 'group_projects_page' : 'team_projects_page';
    $view = $this->container->get('entity_type.manager')->getStorage('view')->load('projects')->getExecutable();
    $view->setDisplay($display);
    $view->setArguments(['acme', '999']);
    $view->preExecute();
    $view->execute();

    self::assertTrue((bool) ($view->build_info['fail'] ?? FALSE));
    self::assertSame([], $view->result);
  }

  /**
   * The Projects list narrows by group and by team, OR within, AND across.
   */
  public function testListFiltersByGroupAndTeam(): void {
    $id = fn (string $name): string => (string) $this->entities[$name]->id();
    $six = array_map(fn (int $n): string => $id("p$n"), range(1, 6));

    self::assertEqualsCanonicalizing($six, $this->listed(['group' => [$id('group')]]));
    self::assertEqualsCanonicalizing([$id('foreign')], $this->listed(['team' => [$id('other_team')]]));
    self::assertEqualsCanonicalizing(
      [...$six, $id('foreign')],
      $this->listed(['team' => [$id('team'), $id('other_team')]]),
    );
    self::assertSame([], $this->listed(['group' => [$id('group')], 'team' => [$id('other_team')]]));
  }

  /**
   * A project in two chosen teams is listed once.
   */
  public function testTeamFilterListsEachProjectOnce(): void {
    $outside = $this->create('outside', 'bb_project', [
      'name' => 'Outside',
      'key' => 'OUT',
      'group_id' => $this->entities['other_group']->id(),
      'teams' => [$this->entities['empty_team']->id()],
    ]);
    $both = [(string) $this->entities['team']->id(), (string) $this->entities['other_team']->id()];
    $this->entities['p1']->set('teams', $both)->save();

    $ids = $this->listed(['team' => $both]);

    self::assertSame(array_unique($ids), $ids);
    self::assertCount(7, $ids);
    self::assertNotContains((string) $outside->id(), $ids, 'The filter applies.');
  }

  /**
   * The options are this workspace's groups and teams by name; others refused.
   */
  public function testFilterOptionsStayInTheWorkspace(): void {
    $beta = $this->create('beta', 'bb_workspace', ['name' => 'Beta', 'slug' => 'beta']);
    $beta_group = $this->create('beta_group', 'bb_group', ['name' => 'Beta group', 'workspace_id' => $beta->id()]);
    $this->create('beta_team', 'bb_team', ['name' => 'Beta crew', 'workspace_id' => $beta->id()]);

    $view = $this->container->get('entity_type.manager')->getStorage('view')->load('projects')->getExecutable();
    $view->setDisplay('workspace_list');
    $view->setArguments(['acme']);
    $view->initHandlers();
    foreach ([
      'group_id' => ['Empty', 'Other', 'Platform'],
      'teams_target_id' => ['Crew', 'Empty crew', 'Other crew'],
    ] as $filter => $names) {
      self::assertInstanceOf(InOperator::class, $view->filter[$filter]);
      self::assertSame($names, array_values(array_map('strval', $view->filter[$filter]->getValueOptions())));
    }

    self::assertSame(
      [],
      $this->listed(['group' => [(string) $beta_group->id()]]),
      'Another workspace\'s group lists nothing.',
    );
  }

  /**
   * The workspace Projects list rows for some exposed input.
   *
   * @param array<string, array<int, string>> $input
   *   The exposed filter input.
   *
   * @return array<int, string>
   *   The listed project ids.
   */
  private function listed(array $input = []): array {
    // Multi-value input arrives as the query string, as on a real request.
    $request = Request::create('/acme/projects', 'GET', $input);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $stack = $this->container->get('request_stack');
    $stack->push($request);
    try {
      return $this->viewResultIds('projects', ['acme'], 'workspace_list');
    }
    finally {
      $stack->pop();
    }
  }

  /**
   * The URL segment of the entity type.
   */
  private function segment(string $type): string {
    return $type === 'bb_group' ? 'group' : 'team';
  }

  /**
   * Renders a fixture entity's `full` display on its canonical route.
   */
  private function renderFull(string $type, string $name): string {
    $entity = $this->entities[$name];
    $workspace = $this->entities['workspace'];
    $request = Request::create('/acme/' . $this->segment($type) . '/' . $entity->id());
    $route = $this->container->get('router.route_provider')->getRouteByName("entity.$type.canonical");
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, "entity.$type.canonical");
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set('bb_workspace', $workspace);
    $request->attributes->set($type, $entity);
    $raw = ['bb_workspace' => 'acme', $type => (string) $entity->id()];
    $request->attributes->set('_raw_variables', new ParameterBag($raw));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);

    $build = $this->container->get('entity_type.manager')->getViewBuilder($type)->view($entity, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Writes the shipped `full` view mode and display of one entity type.
   */
  private function installFullDisplay(string $type): void {
    $module = $this->container->get('extension.list.module')->getPath('bb_core');
    $recipe = dirname(DRUPAL_ROOT) . '/recipes/bakers/config';
    $target = $this->container->get('config.storage');
    foreach ([
      "core.entity_view_mode.$type.full" => $module . '/config/optional',
      "core.entity_view_display.$type.$type.full" => $recipe,
    ] as $config => $directory) {
      $data = Yaml::decode((string) file_get_contents("$directory/$config.yml"));
      $data = $this->withoutUnknownSources($data);
      $data['uuid'] = $this->container->get('uuid')->generate();
      $target->write($config, $data);
    }
  }

  /**
   * Creates and saves a fixture entity.
   *
   * @param string $name
   *   The fixture name.
   * @param string $entity_type_id
   *   The entity type.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function create(string $name, string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')->getStorage($entity_type_id)->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $this->entities[$name] = $entity;
  }

  /**
   * Creates an active account with its own role.
   */
  private function account(string $name): UserInterface {
    $role_id = 'r_' . $name;
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => $role_id, 'label' => $role_id])->save();
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1, 'roles' => [$role_id]]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

}
