<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\bb_core\Controller\RetiredEditSurfaceController;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Routing\BbMachineRouteProvider;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Machine product Overview and user-area canonical.
 *
 * Listing names link to Overview at `/user/{user}/machine/{id}`, whose cards
 * edit the machine; Delete opens `/user/{user}/machine/{id}/delete`. The
 * heartbeat creates machines; there are no admin pages.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class MachineOverviewTest extends KernelTestBase {

  use ShippedDisplayTrait;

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
    'field', 'og', 'island', 'link', 'text', 'filter', 'views', 'path_alias',
    'better_exposed_filters', 'ui_patterns', 'ui_patterns_views',
    'ui_patterns_field', 'ui_patterns_field_formatters',
    'display_builder', 'display_builder_views', 'display_builder_entity_view',
    'bb_core',
  ];

  /**
   * The workspace the fixtures live in.
   */
  private ContentEntityInterface $home;

  /**
   * A named machine owned by the lead in the home workspace.
   */
  private BbMachineInterface $labelled;

  /**
   * Ranked accounts in the home workspace.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $accounts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_machine', 'bb_conductor', 'bb_ticket',
      'bb_thread', 'bb_run', 'path_alias',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'views']);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->installOgScopeFixture();
    $this->createAccount('root', []);

    $this->home = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);

    foreach (['lead', 'contributor', 'guest'] as $rank) {
      $account = $this->createAccount($rank, []);
      $this->addMembership($this->home, $account, [$rank]);
      $this->accounts[$rank] = $account;
    }

    $labelled = $this->create('bb_machine', [
      'name' => 'Alpha',
      'host_key' => 'host-alpha',
      'owner_user_id' => $this->accounts['lead']->id(),
      'max_parallel' => 4,
      'current_load' => 1,
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $labelled);
    $this->labelled = $labelled;

    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The canonical route is the product Overview, not a controller.
   */
  public function testCanonicalRouteRendersTheOwnedMachine(): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('entity.bb_machine.canonical');

    self::assertSame('/user/{user}/machine/{bb_machine}', $route->getPath());
    self::assertSame('bb_machine.full', $route->getDefault('_entity_view'));
    self::assertSame('bb_machine.view', $route->getRequirement('_entity_access'));
    self::assertNull($route->getDefault('_controller'));
    self::assertFalse($route->getOption('_admin_route'));
    self::assertSame('entity:user', $route->getOption('parameters')['user']['type'] ?? NULL);
    self::assertSame('TRUE', $route->getRequirement('_bb_machine_owner_match'));
  }

  /**
   * The title callback names the machine, not the workspace ahead of it.
   */
  public function testCanonicalRouteKeepsAnExplicitMachineTitleCallback(): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName('entity.bb_machine.canonical');

    self::assertSame(
      BbMachineRouteProvider::class . '::title',
      $route->getDefault('_title_callback'),
    );
    self::assertSame('Alpha', BbMachineRouteProvider::title($this->labelled));

  }

  /**
   * The former edit url still leads to View.
   */
  public function testFormerEditUrlIsRetired(): void {
    $retired = $this->container->get('router.route_provider')
      ->getRouteByName('bb_core.bb_machine.edit_retired');
    self::assertSame('/user/{user}/machine/{bb_machine}/edit', $retired->getPath());
    self::assertSame(RetiredEditSurfaceController::class . '::redirect', $retired->getDefault('_controller'));
    self::assertSame('bb_machine.view', $retired->getRequirement('_entity_access'));
    self::assertSame('TRUE', $retired->getRequirement('_bb_machine_owner_match'));
    self::assertFalse($retired->getOption('_admin_route'));
  }

  /**
   * Settings is the owner's edit form in the user area.
   */
  public function testSettingsIsTheOwnersEditForm(): void {
    $settings = $this->container->get('router.route_provider')
      ->getRouteByName('bb_core.bb_machine.settings');
    self::assertSame('/user/{user}/machine/{bb_machine}/settings', $settings->getPath());
    self::assertSame('bb_machine.settings', $settings->getDefault('_entity_form'));
    self::assertSame('bb_machine.update', $settings->getRequirement('_entity_access'));
    self::assertSame('TRUE', $settings->getRequirement('_bb_machine_owner_match'));
    self::assertFalse($settings->getOption('_admin_route'));
  }

  /**
   * Settings offer Delete in a danger zone to the owner and the admin only.
   */
  public function testSettingsOfferDeleteOnlyToWhoMayDelete(): void {
    $builder = $this->container->get('entity.form_builder');
    $this->actAs($this->accounts['contributor']);
    self::assertArrayNotHasKey('danger_zone', $builder->getForm($this->labelled, 'settings'));
    $this->actAs($this->accounts['lead']);
    $form = $builder->getForm($this->labelled, 'settings');
    self::assertSame('Delete machine', (string) ($form['danger_zone']['#props']['title'] ?? ''));
    $this->actAs($this->createAccount('machine-admin', ['administer bakers']));
    $form = $builder->getForm($this->labelled, 'settings');
    self::assertSame('Delete machine', (string) ($form['danger_zone']['#props']['title'] ?? ''));
  }

  /**
   * Delete sits in the owner's user area, with today's delete access.
   */
  public function testDeleteIsInTheUserArea(): void {
    $delete = $this->container->get('router.route_provider')
      ->getRouteByName('entity.bb_machine.delete_form');
    self::assertSame('/user/{user}/machine/{bb_machine}/delete', $delete->getPath());
    self::assertSame('bb_machine.delete', $delete->getDefault('_entity_form'));
    self::assertSame('bb_machine.delete', $delete->getRequirement('_entity_access'));
    self::assertSame('TRUE', $delete->getRequirement('_bb_machine_owner_match'));
    self::assertFalse($delete->getOption('_admin_route'));
  }

  /**
   * View and Settings are the product tabs; there are no admin routes.
   */
  public function testViewIsTheProductTabAndNoAdminRoutes(): void {
    self::assertSame([], $this->container->get('router.route_provider')->getRoutesByNames([
      'entity.bb_machine.collection',
      'entity.bb_machine.add_form',
      'entity.bb_machine.edit_form',
    ]));

    self::assertSame(
      ['entity.bb_machine.canonical', 'bb_core.bb_machine.settings'],
      $this->tabRoutesOn('entity.bb_machine.canonical', $this->accounts['lead']),
    );
    self::assertSame(
      ['View', 'Settings'],
      $this->tabTitlesOn('entity.bb_machine.canonical', $this->accounts['lead']),
    );
  }

  /**
   * Another account sees no Settings tab.
   *
   * Its own test: the tab manager caches one route's tabs per instance.
   */
  public function testOthersSeeNoSettingsTab(): void {
    self::assertNotContains(
      'bb_core.bb_machine.settings',
      $this->tabRoutesOn('entity.bb_machine.canonical', $this->accounts['contributor']),
    );
  }

  /**
   * The canonical and delete URLs sit under the owner's user area.
   */
  public function testProductUrlsAreUserArea(): void {
    $this->actAs($this->accounts['lead']);
    $base = '/user/' . $this->accounts['lead']->id() . '/machine/' . $this->labelled->id();
    self::assertSame($base, $this->labelled->toUrl()->toString());
    self::assertSame($base . '/delete', $this->labelled->toUrl('delete-form')->toString());
  }

  /**
   * Listing names link to the product canonical.
   */
  public function testListingNameLinksToTheEntity(): void {
    $this->installShippedView('views.view.machines');
    // The row is the machine in its list-item display.
    $display = $this->container->get('entity_type.manager')->getStorage('entity_view_display')->load('bb_machine.bb_machine.list_item');
    self::assertNotNull($display);
    $sources = $display->getThirdPartySetting('display_builder', 'sources');
    $name = $sources[0]['source']['component']['slots']['headline']['sources'][0]['source']['component']['slots']['value']['sources'][0]['source']['field:bb_machine:bb_machine:name']['value']['sources'][0]['source'];
    self::assertTrue($name['settings']['link_to_entity']);
    self::assertStringNotContainsString('host_key', json_encode($sources, JSON_THROW_ON_ERROR));
  }

  /**
   * Overview renders host key and capacity.
   */
  public function testOverviewRendersHostKeyAndCapacity(): void {
    $this->installOverviewDisplay();
    $this->container->get('account_switcher')->switchTo($this->accounts['lead']);
    $html = $this->renderFull($this->labelled);
    self::assertStringContainsString('Host key', $html);
    self::assertStringContainsString('host-alpha', $html);
    self::assertStringContainsString('Max parallel', $html);
    self::assertStringContainsString('4', $html);
    self::assertStringContainsString('Current load', $html);
    self::assertStringContainsString('>1<', $html);
    self::assertStringContainsString('Owner', $html);
    self::assertStringNotContainsString('Workspace', $html);

    $this->labelled->setCurrentLoad(0)->save();
    $zero = $this->renderFull($this->labelled);
    self::assertStringContainsString('Current load', $zero);
    self::assertStringContainsString('>0<', $zero);
  }

  /**
   * The Overview names the readable tickets with a place, and counts the rest.
   */
  public function testOverviewShowsWhichTicketsHoldThePlaces(): void {
    $this->installOverviewDisplay();
    $this->installShippedView('views.view.conductor_tickets');
    $this->labelled->set('max_parallel', 2)->save();
    $away = $this->create('bb_workspace', ['name' => 'Away', 'slug' => 'away']);

    $this->actAs($this->accounts['lead']);
    self::assertStringContainsString('0 of 2 places taken', $this->renderFull($this->labelled));

    // Not the lead's own: an owner sees their tickets everywhere.
    $this->actAs($this->accounts['contributor']);
    $held = $this->ticketWithPlace($this->home, 'HOME', 'Readable ticket', 'review');
    $hidden = $this->ticketWithPlace($away, 'AWAY', 'Secret ticket', 'working');
    $this->actAs($this->accounts['lead']);
    $html = $this->renderFull($this->labelled);
    self::assertStringContainsString('2 of 2 places taken', $html);
    self::assertStringContainsString('Readable ticket', $html);
    self::assertStringContainsString((string) $held->get('identifier')->value, $html);
    self::assertMatchesRegularExpression('/review/i', $html);
    // A healthy ticket has no health reason to show.
    self::assertDoesNotMatchRegularExpression('/for \d+ days/', $html);
    self::assertStringContainsString('1 more ticket you may not see', $html);
    self::assertStringNotContainsString('Secret ticket', $html);
    self::assertStringNotContainsString((string) $hidden->get('identifier')->value, $html);

    $held->set('frozen', TRUE)->save();
    $html = $this->renderFull($this->labelled);
    self::assertStringContainsString('1 of 2 places taken', $html);
    self::assertStringNotContainsString('Readable ticket', $html);
  }

  /**
   * The Overview lists the machine's conductors, Restart runs for the owner.
   */
  public function testOverviewListsConductorsWithRestartRunsForTheOwner(): void {
    $shipped = (string) file_get_contents(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/core.entity_view_display.bb_machine.bb_machine.full.yml');
    self::assertStringContainsString("plugin_id: 'views_block:conductors-machine_conductors'", $shipped);
    self::assertStringContainsString('source_id: bb_machine_actions', $shipped);

    $this->installShippedView('views.view.conductors');
    $group = $this->create('bb_group', ['name' => 'Core', 'workspace_id' => $this->home->id()]);
    // A team, so the project is not private to whoever saved it.
    $team = $this->create('bb_team', ['name' => 'Core team', 'workspace_id' => $this->home->id()]);
    $project = $this->create('bb_project', [
      'name' => 'Platform',
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    $conductor = [
      'project_id' => $project->id(),
      'owner_user_id' => $this->accounts['lead']->id(),
      'status' => 'online',
    ];
    $north = $this->create('bb_conductor', $conductor + [
      'conductor_id' => 'c-north',
      'label' => 'North conductor',
      'machine' => $this->labelled->id(),
    ]);
    $this->create('bb_conductor', $conductor + ['conductor_id' => 'c-south', 'label' => 'South conductor']);

    $this->container->get('account_switcher')->switchTo($this->accounts['lead']);
    $html = $this->renderMachineConductors();
    self::assertStringContainsString('North conductor', $html);
    self::assertStringNotContainsString('South conductor', $html);
    self::assertStringContainsString('>Platform<', $html, 'Each conductor row names its project.');
    preg_match('/<a\s[^>]*href="([^"]*)"/', $html, $link);
    self::assertSame($north->toUrl()->toString(), html_entity_decode($link[1] ?? ''), 'The label opens the conductor.');
    self::assertStringContainsString('Restart runs', $html);
    // The row action opens its confirmation in the overlay, like the buttons.
    self::assertStringContainsString('#bakers-overlay', $html);
    self::assertStringContainsString('_wrapper_format=island_dialog', $html);

    $admin = $this->createAccount('admin', ['administer bakers']);
    $this->container->get('account_switcher')->switchTo($admin);
    $html = $this->renderMachineConductors();
    self::assertStringContainsString('North conductor', $html);
    self::assertStringNotContainsString('Restart runs', $html);
  }

  /**
   * The account's conductors render in the same row as every conductor list.
   *
   * The row carries no project cell: the label names the conductor, and a
   * project's own listing would repeat one project in every row.
   */
  public function testAccountConductorsRenderTheConductorRow(): void {
    $this->installShippedView('views.view.conductors');
    $group = $this->create('bb_group', ['name' => 'Core', 'workspace_id' => $this->home->id()]);
    $project = $this->create('bb_project', ['name' => 'Platform', 'group_id' => $group->id()]);
    $this->create('bb_conductor', [
      'conductor_id' => 'c-north',
      'label' => 'North conductor',
      'project_id' => $project->id(),
      'owner_user_id' => $this->accounts['lead']->id(),
      'status' => 'online',
    ]);

    $this->container->get('account_switcher')->switchTo($this->accounts['lead']);
    $build = Views::getView('conductors')->executeDisplay('user_list', [(string) $this->accounts['lead']->id()]);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    self::assertStringContainsString('North conductor', $html);
    self::assertStringNotContainsString('data-cell="project_id"', $html);
  }

  /**
   * Saving the shipped full display keeps its hidden list, so recipes reapply.
   */
  public function testShippedFullDisplayHiddenFieldsSurviveSave(): void {
    $this->installOverviewDisplay();
    $name = 'core.entity_view_display.bb_machine.bb_machine.full';
    $shipped = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/' . $name . '.yml'));
    $this->container->get('entity_type.manager')
      ->getStorage('entity_view_display')
      ->load('bb_machine.bb_machine.full')
      ->save();
    self::assertSame($shipped['hidden'], $this->config($name)->get('hidden'));
  }

  /**
   * The owner reaches View and Settings and is sent to View from Edit.
   *
   * Others are refused.
   */
  public function testLeadReachesOverviewAndSettingsAndGuestIsForbidden(): void {
    $overview = '/user/' . $this->accounts['lead']->id() . '/machine/' . $this->labelled->id();
    $edit = $overview . '/edit';
    $settings = $overview . '/settings';

    $this->actAs($this->accounts['lead']);
    self::assertSame(200, $this->statusOf($overview));
    self::assertSame(302, $this->statusOf($edit));
    self::assertSame(200, $this->statusOf($settings));

    $this->actAs($this->accounts['contributor']);
    self::assertSame(403, $this->statusOf($overview));
    self::assertSame(403, $this->statusOf($edit));
    self::assertSame(403, $this->statusOf($settings));

    $this->actAs($this->accounts['guest']);
    self::assertSame(403, $this->statusOf($overview));
    self::assertSame(403, $this->statusOf($edit));
    self::assertSame(403, $this->statusOf($settings));
  }

  /**
   * A `{user}` that is not the owner is 404 on View and Settings.
   */
  public function testMismatchedUserPathIsNotFound(): void {
    $owner = '/user/' . $this->accounts['lead']->id() . '/machine/' . $this->labelled->id();
    $foreign = '/user/' . $this->accounts['contributor']->id() . '/machine/' . $this->labelled->id();

    $this->actAs($this->accounts['lead']);
    self::assertSame(200, $this->statusOf($owner));
    self::assertSame(302, $this->statusOf($owner . '/edit'));
    self::assertSame(404, $this->statusOf($foreign));
    self::assertSame(404, $this->statusOf($foreign . '/edit'));
    self::assertSame(200, $this->statusOf($owner . '/settings'));
    self::assertSame(404, $this->statusOf($foreign . '/settings'));
  }

  /**
   * The route names of the tab row rendered on one route, for one account.
   *
   * @return array<string>
   *   The tab route names the manager built, in its order.
   */
  private function tabRoutesOn(string $route_name, UserInterface $account): array {
    return array_values(array_map(
      static fn (array $tab): string => $tab['#link']['url']->getRouteName(),
      $this->localTasksOn($route_name, $account),
    ));
  }

  /**
   * The titles of the tab row rendered on one route, for one account.
   *
   * @return array<string>
   *   The tab titles the manager built, in its order.
   */
  private function tabTitlesOn(string $route_name, UserInterface $account): array {
    return array_values(array_map(
      static fn (array $tab): string => (string) $tab['#link']['title'],
      $this->localTasksOn($route_name, $account),
    ));
  }

  /**
   * The local-task render arrays on one route, for one account.
   *
   * @return array<int|string, array<string, mixed>>
   *   The tabs the manager built, in its order.
   */
  private function localTasksOn(string $route_name, UserInterface $account): array {
    $this->actAs($account);
    $route = $this->container->get('router.route_provider')->getRouteByName($route_name);
    $request = Request::create(
      '/user/' . $this->accounts['lead']->id() . '/machine/' . $this->labelled->id(),
    );
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route_name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set('user', $this->accounts['lead']);
    $request->attributes->set('bb_machine', $this->labelled);
    $request->attributes->set('_raw_variables', new ParameterBag([
      'user' => (string) $this->accounts['lead']->id(),
      'bb_machine' => (string) $this->labelled->id(),
    ]));
    $this->container->get('request_stack')->push($request);

    $manager = $this->container->get('plugin.manager.menu.local_task');
    $manager->clearCachedDefinitions();
    $tabs = $manager->getLocalTasks($route_name, 0)['tabs'];
    $this->container->get('request_stack')->pop();
    // The manager marks a tab the account may not open; it never renders.
    return array_filter($tabs, static fn (array $tab): bool => $tab['#access']->isAllowed());
  }

  /**
   * Runs a request through the real HTTP kernel and returns its status.
   */
  private function statusOf(string $path): int {
    $request = Request::create($path);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('request_stack')->pop();
    return $response->getStatusCode();
  }

  /**
   * Makes an account the current user for the requests that follow.
   */
  private function actAs(UserInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Creates a user holding exactly the given permissions.
   *
   * @param string $name
   *   The account name.
   * @param array<string> $permissions
   *   Site-wide permissions granted on a dedicated role.
   */
  private function createAccount(string $name, array $permissions): UserInterface {
    $role_id = 'r_' . str_replace('-', '_', $name);
    $this->container->get('entity_type.manager')->getStorage('user_role')
      ->create(['id' => $role_id, 'label' => $role_id])->save();
    if ($permissions !== []) {
      Role::load($role_id)->grantPermissions($permissions)->save();
    }
    $user = $this->container->get('entity_type.manager')->getStorage('user')
      ->create(['name' => $name, 'status' => 1, 'roles' => [$role_id]]);
    self::assertInstanceOf(UserInterface::class, $user);
    $user->save();
    return $user;
  }

  /**
   * Creates and saves an entity of the given type.
   *
   * @param string $entity_type_id
   *   The entity type id.
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage($entity_type_id)
      ->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

  /**
   * Creates a ticket that holds a place on the machine.
   */
  private function ticketWithPlace(ContentEntityInterface $workspace, string $prefix, string $title, string $state): ContentEntityInterface {
    $group = $this->create('bb_group', ['name' => $prefix, 'workspace_id' => $workspace->id()]);
    $team = $this->create('bb_team', ['name' => $prefix, 'workspace_id' => $workspace->id()]);
    $project = $this->create('bb_project', [
      'name' => $prefix,
      'ticket_prefix' => $prefix,
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    return $this->create('bb_ticket', [
      'title' => $title,
      'state' => $state,
      'workflow' => 'bb_work',
      'project_id' => $project->id(),
      'place_machine' => $this->labelled->id(),
    ]);
  }

  /**
   * Renders the product Overview the way the canonical route does.
   */
  private function renderFull(BbMachineInterface $machine): string {
    $this->container->get('theme_installer')->install(['bb_theme']);
    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('bb_machine')
      ->view($machine, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Renders the machine's conductor block.
   */
  private function renderMachineConductors(): string {
    $build = Views::getView('conductors')->executeDisplay('machine_conductors', [(string) $this->labelled->id()]);
    return $build === NULL ? '' : (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Writes the two shipped config objects the `full` view mode needs.
   */
  private function installOverviewDisplay(): void {
    $this->installConfig(['display_builder']);
    $module = $this->container->get('extension.list.module')->getPath('bb_core');
    $recipe = dirname(DRUPAL_ROOT) . '/recipes/bakers/config';
    $target = $this->container->get('config.storage');
    foreach ([
      'core.entity_view_mode.bb_machine.full' => $module . '/config/optional',
      'core.entity_view_display.bb_machine.bb_machine.full' => $recipe,
    ] as $name => $directory) {
      $file = $directory . '/' . $name . '.yml';
      self::assertFileExists($file, sprintf('%s ships on the recipe path.', $name));
      $data = Yaml::decode((string) file_get_contents($file));
      $data = $this->withoutUnknownSources($data);
      $data['uuid'] = $this->container->get('uuid')->generate();
      $target->write($name, $data);
    }
  }

}
