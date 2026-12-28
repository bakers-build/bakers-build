<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_activity\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\bb_core\Kernel\ProjectsViewTestTrait;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The five newest activities on an Overview, and the tab that lists them all.
 *
 * Project, group, team, machine and runner each have a block display and a
 * page display of the `activities` view; the block's More leads to the page.
 */
#[Group('bb_activity')]
#[RunTestsInSeparateProcesses]
final class ActivitiesTabTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use ProjectsViewTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'markdown_easy', 'og', 'island',
    'views', 'block', 'path_alias',
    'ui_patterns', 'ui_patterns_views', 'ui_patterns_field', 'ui_patterns_field_formatters',
    'display_builder', 'display_builder_views', 'display_builder_entity_view',
    'bb_core', 'bb_activity',
  ];

  /**
   * Fixture entities by name.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $entities = [];

  /**
   * The workspace lead who owns the machine and the runner.
   */
  private UserInterface $reader;

  /**
   * An account without any membership.
   */
  private UserInterface $stranger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket', 'bb_thread', 'bb_run',
      'bb_comment', 'bb_activity', 'bb_notification_setting', 'path_alias',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'views']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installOgScopeFixture();
    // User 1 bypasses every access check; consume that uid.
    $this->account('root');
    $this->reader = $this->account('reader');
    $this->stranger = $this->account('stranger');

    $workspace = $this->create('workspace', 'bb_workspace', ['name' => 'Acme', 'slug' => 'acme']);
    $this->addMembership($workspace, $this->reader, ['lead']);
    $group = $this->create('group', 'bb_group', ['name' => 'Platform', 'workspace_id' => $workspace->id()]);
    $team = $this->create('team', 'bb_team', ['name' => 'Crew', 'workspace_id' => $workspace->id()]);
    $this->create('project', 'bb_project', [
      'name' => 'Project',
      'key' => 'ACT',
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    // Private to someone else, in the same group: the reader reads none of it.
    $this->create('secret', 'bb_project', [
      'name' => 'Secret',
      'key' => 'SECRET',
      'group_id' => $group->id(),
      'owner_user_id' => $this->stranger->id(),
    ]);
    $machine = $this->create('machine', 'bb_machine', [
      'name' => 'Machine',
      'host_key' => 'host',
      'owner_user_id' => $this->reader->id(),
    ]);
    $this->create('conductor', 'bb_conductor', [
      'conductor_id' => 'runner',
      'label' => 'Runner',
      'owner_user_id' => $this->reader->id(),
      'status' => 'online',
      'project_id' => $this->entities['project']->id(),
      'machine' => $machine->id(),
      'states' => ['plan'],
    ]);

    $this->installShippedView('views.view.activities');
    $this->container->get('router.builder')->rebuild();
    $this->container->get('account_switcher')->switchTo($this->reader);
  }

  /**
   * The five entities whose Overview lists activities.
   *
   * @return array<string, array{string, string}>
   *   The scope and its tab's internal path, by label.
   */
  public static function scopes(): array {
    return [
      'project' => ['project', '/_workspace/{bb_workspace}/project/{bb_project}/activities'],
      'group' => ['group', '/_workspace/{bb_workspace}/group/{bb_group}/activities'],
      'team' => ['team', '/_workspace/{bb_workspace}/team/{bb_team}/activities'],
      'machine' => ['machine', '/user/{user}/machine/{bb_machine}/activities'],
      'runner' => ['conductor', '/_workspace/{bb_workspace}/runner/{bb_conductor}/activities'],
    ];
  }

  /**
   * Six activities: the five newest, and More opens this entity's tab.
   */
  #[DataProvider('scopes')]
  public function testOverviewListsTheFiveNewestAndLinksToTheTab(string $scope): void {
    $ids = $this->activities('project', 6);

    self::assertSame(array_slice($ids, 0, 5), $this->overviewIds($scope));
    $more = $this->more($scope);
    self::assertCount(1, $more);
    self::assertSame($this->entities[$scope]->toUrl()->toString() . '/activities', $more->attr('href'));
  }

  /**
   * Five readable activities: no More, also when unreadable ones are newer.
   */
  #[DataProvider('scopes')]
  public function testNoMoreWhenAllReadableActivitiesFit(string $scope): void {
    $ids = $this->activities('project', 5);
    $this->activities('secret', 2, 100);

    self::assertSame($ids, $this->overviewIds($scope));
    self::assertCount(0, $this->more($scope));
  }

  /**
   * The tab lists every activity of its entity, newest first, over its pages.
   */
  #[DataProvider('scopes')]
  public function testTabListsEveryActivity(string $scope, string $path): void {
    $route = $this->container->get('router.route_provider')->getRouteByName($this->tabRoute($scope));
    self::assertSame($path, $route->getPath());
    $this->activities('secret', 2);
    $ids = $this->activities('project', 52);

    $listed = [];
    foreach ([0, 1] as $page) {
      $view = Views::getView('activities');
      self::assertNotNull($view);
      $view->setDisplay($scope . '_page');
      $view->setCurrentPage($page);
      $view->setArguments(array_values($this->rawParameters($scope)));
      $view->preExecute();
      $view->execute();
      foreach ($view->result as $row) {
        $listed[] = (int) $row->_entity->id();
      }
    }
    self::assertSame($ids, $listed);
  }

  /**
   * Another entity's tab lists none of these activities, and says so.
   */
  public function testTabIgnoresOtherEntities(): void {
    $this->activities('project', 1);
    $this->activities('secret', 1);
    $workspace_id = $this->entities['workspace']->id();
    $project = $this->create('other_project', 'bb_project', [
      'name' => 'Other project',
      'key' => 'OTHER',
      'group_id' => $this->entities['group']->id(),
    ]);
    $other = [
      'project' => $project,
      'conductor' => $this->create('other_conductor', 'bb_conductor', [
        'conductor_id' => 'other-runner',
        'label' => 'Other runner',
        'owner_user_id' => $this->reader->id(),
        'status' => 'online',
        'project_id' => $this->entities['project']->id(),
        'machine' => $this->entities['machine']->id(),
        'states' => ['plan'],
      ]),
      'group' => $this->create('other_group', 'bb_group', ['name' => 'Other', 'workspace_id' => $workspace_id]),
      'team' => $this->create('other_team', 'bb_team', ['name' => 'Other crew', 'workspace_id' => $workspace_id]),
      'machine' => $this->create('other_machine', 'bb_machine', [
        'name' => 'Other machine',
        'host_key' => 'other',
        'owner_user_id' => $this->reader->id(),
      ]),
    ];
    foreach ($other as $scope => $entity) {
      $arguments = array_values($this->rawParameters($scope));
      $arguments[1] = $scope === 'project' ? 'OTHER' : (string) $entity->id();
      self::assertSame([], $this->viewResultIds('activities', $arguments, $scope . '_page'), $scope);
    }
  }

  /**
   * A reader who may read none of the tickets sees the empty text.
   */
  public function testTabOfUnreadableTicketsSaysNoActivity(): void {
    $this->activities('secret', 2);
    self::assertStringContainsString('No activity yet.', $this->rendered('group', 'group_page'));
  }

  /**
   * Every Overview and every tab lists the same row; a run keeps the full one.
   */
  #[DataProvider('scopes')]
  public function testOverviewAndTabListTheCompactRow(string $scope): void {
    $this->activities('project', 1);
    foreach ([$scope, $scope . '_page'] as $display) {
      $html = $this->rendered($scope, $display);
      self::assertStringContainsString('Started work in Plan', $html, $display);
      self::assertStringNotContainsString('data-tag=', $html, $display);
    }
    $view = Views::getView('activities');
    self::assertNotNull($view);
    $view->setDisplay('run_latest');
    self::assertSame('full', $view->display_handler->getOption('row')['options']['view_mode']);
  }

  /**
   * Whoever may not open the Overview may not open the tab.
   */
  #[DataProvider('scopes')]
  public function testTabFollowsTheOverviewsAccess(string $scope): void {
    $access = $this->container->get('access_manager');
    $canonical = 'entity.' . $this->entities[$scope]->getEntityTypeId() . '.canonical';
    $parameters = $this->rawParameters($scope);
    foreach ([$canonical, $this->tabRoute($scope)] as $route) {
      self::assertTrue($access->checkNamedRoute($route, $parameters, $this->reader), $route);
      self::assertFalse($access->checkNamedRoute($route, $parameters, $this->stranger), $route);
    }
  }

  /**
   * A machine's tab under another account's path is refused, as its Overview.
   */
  public function testMachineTabRefusesAnotherOwnersPath(): void {
    $access = $this->container->get('access_manager');
    $parameters = ['user' => (string) $this->stranger->id()] + $this->rawParameters('machine');
    foreach (['entity.bb_machine.canonical', $this->tabRoute('machine')] as $route) {
      self::assertFalse($access->checkNamedRoute($route, $parameters, $this->reader), $route);
    }
  }

  /**
   * Activities stands beside Overview and before Settings.
   */
  #[DataProvider('scopes')]
  public function testTabStandsBetweenOverviewAndSettings(string $scope): void {
    $type = $this->entities[$scope]->getEntityTypeId();
    $tabs = $this->container->get('plugin.manager.menu.local_task')->getDefinitions();
    $tab = $tabs[$this->tabRoute($scope)] ?? NULL;
    self::assertNotNull($tab);
    self::assertSame('Activities', (string) $tab['title']);
    self::assertSame($this->tabRoute($scope), $tab['route_name']);
    self::assertSame("entity.$type.canonical", $tab['base_route']);
    self::assertGreaterThan($tabs["entity.$type.canonical"]['weight'], $tab['weight']);
    self::assertLessThan($tabs["bb_core.$type.settings"]['weight'], $tab['weight']);
  }

  /**
   * The route of the entity's Activities tab.
   */
  private function tabRoute(string $scope): string {
    return "view.activities.{$scope}_page";
  }

  /**
   * The raw route parameters of the entity's pages, in path order.
   *
   * @return array<string, string>
   *   The values, by parameter.
   */
  private function rawParameters(string $scope): array {
    $entity = $this->entities[$scope];
    $first = $scope === 'machine' ? ['user' => (string) $this->reader->id()] : ['bb_workspace' => 'acme'];
    return $first + [$entity->getEntityTypeId() => $scope === 'project' ? 'ACT' : (string) $entity->id()];
  }

  /**
   * The activity ids of the Overview's block, its arguments from the route.
   *
   * @return list<int>
   *   Activity ids, in feed order.
   */
  private function overviewIds(string $scope): array {
    $this->onEntityRoute($this->entities[$scope]);
    return array_values(array_map('intval', $this->viewResultIds('activities', [], $scope)));
  }

  /**
   * The More link of the Overview's rendered block.
   */
  private function more(string $scope): Crawler {
    return (new Crawler($this->rendered($scope, $scope)))
      ->filter('a.button')
      ->reduce(static fn (Crawler $a): bool => trim($a->text()) === 'More');
  }

  /**
   * A display of the entity's activities, rendered on its Overview's route.
   */
  private function rendered(string $scope, string $display): string {
    $this->onEntityRoute($this->entities[$scope]);
    $view = Views::getView('activities');
    self::assertNotNull($view);
    $arguments = $display === $scope ? [] : array_values($this->rawParameters($scope));
    $build = $view->buildRenderable($display, $arguments);
    self::assertIsArray($build);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Records activities of one run on a new ticket of the project.
   *
   * @return list<int>
   *   The activity ids, newest first.
   */
  private function activities(string $project, int $count, int $offset = 0): array {
    $ticket = $this->create("ticket_$project", 'bb_ticket', [
      'title' => "Work in $project",
      'workflow' => 'bb_work',
      'project_id' => $this->entities[$project]->id(),
    ]);
    $run = $this->create("run_$project", 'bb_run', [
      'ticket_id' => $ticket->id(),
      'conductor_id' => $this->entities['conductor']->id(),
      'owner_user_id' => $this->reader->id(),
      'state' => 'claimed',
      'state_at_start' => 'plan',
    ]);
    // Creating the ticket recorded activities of its own.
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_activity');
    $storage->delete($storage->loadByProperties(['ticket_id' => $ticket->id()]));
    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
      $ids[] = (int) $this->create("activity_{$project}_$i", 'bb_activity', [
        'ticket_id' => $ticket->id(),
        'run_id' => $run->id(),
        'kind' => 'claimed',
        'step' => 'plan',
        'created' => 1700000000 + $offset + $i,
      ])->id();
    }
    return array_reverse($ids);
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
    $manager = $this->container->get('entity_type.manager');
    $manager->getStorage('user_role')->create(['id' => "r_$name", 'label' => $name])->save();
    $user = $manager->getStorage('user')->create(['name' => $name, 'status' => 1, 'roles' => ["r_$name"]]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

}
