<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Controller\BbTicketDetailController;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Plugin\Field\FieldWidget\PickerWidgetInterface;
use Drupal\bb_core\Plugin\UiPatterns\Source\BbRunRowSource;
use Drupal\bb_core\Plugin\UiPatterns\Source\EntityFormSource;
use Drupal\state_machine\Plugin\Field\FieldType\StateItemInterface;
use Drupal\ui_patterns\PropTypeInterface;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The ticket-detail screen: one canvas, four regions, no tab row (BB-414 D1).
 *
 * THE SCREEN IS CONFIG: the full entity display owns the canvas and every
 * region. PHP sources provide the derived header and read-only row data;
 * one property entity form provides the configured editable widgets.
 *
 * The content island wraps this route's output. HTMX replaces the property
 * form after a save, preserving the rest of the detail screen.
 *
 * THE TAB ROW IS A REAL REMOVAL, MEASURED. `/bakers/ticket/BB-142` renders a
 * View/Edit local-tasks row today, because `DefaultEntityLocalTaskProvider` was
 * on `bb_ticket`'s handlers and the shell's `content` slot wraps
 * `local_tasks_block` beside `main_page_content`. The removal is scoped to the
 * ENTITY TYPE rather than to the shell: dropping the block from the layout
 * would take the team screen's six tabs with it, and those are there on
 * purpose. `testTheTeamScreenKeepsItsTabs()` is that scope, asserted rather
 * than asserted-about.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketDetailScreenTest extends KernelTestBase {

  use UserCreationTrait;
  use TicketNavigationViewsTrait;
  use RunsNavigationViewsTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine', 'views',
    // BB-556 — 'file': bb_run's log_file/error_log_file base fields are
    // entity_reference targeting 'file', and the storage schema install
    // throws a FieldException resolving that target if the module is absent.
    'field', 'og', 'link', 'text', 'filter', 'file', 'image', 'markdown_easy',
    'bb_core', 'island',
    'bb_property_access_test',
    // THE BODY'S OWN STACK, AND IT IS HERE BECAUSE THE ZONES WERE NOT
    // MEASURED WITHOUT IT (BB-414). Every assertion in this class used to
    // stop at the canvas: `main` was the view builder's lazy build, so the
    // three zones the `full` display composes were never rendered and the Run
    // history zone could — and did — ship as a heading over nothing. These
    // five are what turns `main` from a promise into markup.
    'display_builder', 'display_builder_entity_view',
    'ui_patterns', 'ui_patterns_field', 'ui_patterns_field_formatters',
    // The `full` display places the Addons inline-card source beside the
    // inspector's `component`, so the module that provides it must be present.
    'serialization', 'jsonapi', 'jsonapi_resources', 'bb_inbox', 'bb_addon',
    // The inspector's Billing row is a bb_track source.
    'datetime', 'bb_track',
  ];

  /**
   * The canonical route the screen hangs off.
   */
  private const ROUTE = 'entity.bb_ticket.canonical';

  /**
   * The copy of a refused pick (spec, Copy).
   */
  private const REFUSAL = 'Someone changed this meanwhile. The page shows their value.';

  /**
   * The ambient workspace.
   */
  private BbWorkspaceInterface $workspace;

  /**
   * The ticket the screen renders.
   */
  private BbTicketInterface $ticket;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // bb_run is installed because BbTicket::preSave() queries runs; without
    // its schema every save here dies with a missing-table SQL error.
    $types = [
      'user', 'og_membership', 'bb_group', 'bb_workspace', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_comment', 'bb_run',
      'bb_conductor', 'bb_term', 'bb_environment', 'bb_addon',
      'bb_track_account', 'bb_track_worklog',
    ];
    foreach ($types as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user', 'display_builder']);
    // UTC, AND NOT CONFIGURABLE PER ACCOUNT. The run row prints a wall-clock
    // string, so without a pinned zone the expected literal is a function of
    // whatever `system.date` the test host happens to carry.
    $this->config('system.date')
      ->set('timezone.default', 'UTC')
      ->set('timezone.user.configurable', FALSE)
      ->save();
    $this->installTicketDetailDisplays();
    // `administer bakers` IS THE RUN ROWS' PRECONDITION, and it is stated
    // rather than inherited from being uid 1. `bb_run` declares that as its
    // `admin_permission`, and `EntityReferenceEntityFormatter` filters its
    // referenced entities by `view` access — so a reader without it gets the
    // Runs heading over an empty zone, which is exactly the shape the
    // unbound `items` prop produced. Reproduced here: with no permission the
    // zone renders 0 rows and every assertion below fails for the wrong reason.
    // uid 1 does NOT bypass this in a kernel test.
    $this->setUpCurrentUser(['uid' => 1], ['administer bakers']);
    $this->installTicketNavigationViews();
    $this->installRunsNavigationViews();
    // bb_track's Time tab on a team needs the route of its view's display.
    $worklog = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/views.view.worklog.yml'));
    View::create([
      'id' => 'worklog',
      'label' => 'Worklog navigation route',
      'base_table' => 'users_field_data',
      'base_field' => 'uid',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => ['access' => ['type' => 'none']],
        ],
        'team' => [
          'id' => 'team',
          'display_title' => 'Team',
          'display_plugin' => 'page',
          'position' => 1,
          'display_options' => ['path' => $worklog['display']['team']['display_options']['path']],
        ],
      ],
    ])->save();
    // The team's Projects tab needs the route of its view's page display.
    $projects = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/views.view.projects.yml'));
    View::create([
      'id' => 'projects',
      'label' => 'Projects navigation route',
      'base_table' => 'users_field_data',
      'base_field' => 'uid',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => ['access' => ['type' => 'none']],
        ],
        'team_projects_page' => [
          'id' => 'team_projects_page',
          'display_title' => 'Team projects',
          'display_plugin' => 'page',
          'position' => 1,
          'display_options' => ['path' => $projects['display']['team_projects_page']['display_options']['path']],
        ],
      ],
    ])->save();
    $this->container->get('router.builder')->rebuild();

    $storage = $this->container->get('entity_type.manager');
    $workspace = $storage->getStorage('bb_workspace')
      ->create(['name' => 'Acme', 'slug' => 'acme']);
    $workspace->save();
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $this->workspace = $workspace;

    $project = $storage->getStorage('bb_project')
      ->create(['name' => 'bakers.build Platform', 'workspace_id' => $workspace->id()]);
    $project->save();

    $ticket = $storage->getStorage('bb_ticket')->create([
      'workflow' => 'bb_work',
      'title' => 'Add designbook entity view-mode for bb_ticket',
      'state' => 'working',
      'project_id' => $project->id(),
      // THE DESCRIPTION IS NOT DECORATION HERE. The `full` display's
      // Description zone feeds `rich-text.body` from `description:processed`.
      // It USED TO BE a REQUIRED prop, and an empty description dropped it and
      // made SDC refuse the whole render: measured on the live screen,
      // `/bakers/ticket/GL-E2E-DROPSH` answered 500 where
      // `/bakers/ticket/BB-142` answered 200. The test named for that case is
      // below; the fixture states a description so every OTHER assertion here
      // measures the Runs zone and not that.
      'description' => ['value' => 'Wire the ticket detail screen.', 'format' => 'bb_rich'],
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    $this->ticket = $ticket;
  }

  /**
   * The canonical route renders the full entity view.
   */
  public function testCanonicalRouteRendersTheFullEntityView(): void {
    $route = $this->container->get('router.route_provider')
      ->getRouteByName(self::ROUTE);

    self::assertSame('bb_ticket.full', $route->getDefault('_entity_view'));
    self::assertFalse($route->hasDefault('_controller'));
    self::assertSame(
      BbTicketDetailController::class . '::title',
      $route->getDefault('_title_callback'),
    );
  }

  /**
   * The property operation builds configured widgets in one entity form.
   */
  public function testPropertyOperationUsesConfiguredEntityForm(): void {
    $definition = $this->container->get('entity_type.manager')->getDefinition('bb_ticket');
    self::assertTrue($definition->hasFormClasses() && $definition->getFormClass('property') !== NULL, 'The property operation must be available to the entity form builder.');
    $form = $this->container->get('entity_type.manager')->getFormObject('bb_ticket', 'property');
    self::assertInstanceOf(ContentEntityForm::class, $form);
    $form->setEntity($this->ticket);
    $state = new FormState();
    $built = $form->buildForm([], $state);
    self::assertSame('property', $form->getFormDisplay($state)->getMode());
    foreach (['assignee_user_id', 'reviewers', 'conductor_id', 'priority', 'labels'] as $field) {
      self::assertNotNull($form->getFormDisplay($state)->getRenderer($field));
      self::assertSame('bb_picker', $form->getFormDisplay($state)->getRenderer($field)->getPluginId());
      self::assertArrayHasKey($field, $built);
    }
  }

  /**
   * A denied property keeps its place, but exposes neither input nor snapshot.
   */
  public function testPropertyFormRespectsPartialFieldAccess(): void {
    $this->ticket->set('branch_name', 'secret-branch')->set('priority', 2)->save();
    $this->container->get('state')->set('bb_property_access_test.denied', [
      'edit' => ['conductor_id'],
      'view' => ['priority', 'branch_name'],
    ]);
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');
    $snapshot = json_decode(base64_decode(strtr($form['property_baseline']['#default_value'], '-_', '+/')), TRUE);
    self::assertArrayNotHasKey('priority', $snapshot);
    $html = (string) $this->container->get('renderer')->renderInIsolation($form);
    self::assertStringNotContainsString('secret-branch', $html);
    self::assertStringNotContainsString('data-option-picker-name="conductor_id"', $html);
    self::assertStringNotContainsString('data-option-picker-name="priority"', $html);
    $previous = -1;
    // The form is the property block, in its groups.
    foreach (['Assignee', 'Reviewers', 'Priority', 'Labels', 'Runner', 'Parent'] as $label) {
      $position = strpos($html, $label);
      self::assertIsInt($position);
      self::assertGreaterThan($previous, $position);
      $previous = $position;
    }
  }

  /**
   * A rejected reference stays visible and submitted when retrying an edit.
   */
  public function testPropertyWidgetRetainsAnUnavailableAttempt(): void {
    $display = $this->container->get('entity_type.manager')->getStorage('entity_form_display')->load('bb_ticket.bb_ticket.property');
    $this->ticket->set('conductor_id', 2147483647);
    $widget = $display->getRenderer('conductor_id');
    self::assertInstanceOf(PickerWidgetInterface::class, $widget);
    $element = $widget->pickerElement($this->ticket->get('conductor_id'));
    self::assertSame(['2147483647'], $element['#props']['values']);
    self::assertSame('Unavailable selection (2147483647)', (string) $element['#props']['value_label']);
  }

  /**
   * The header stall surfaces follow blockers and the freeze age.
   *
   * "blocked" depends on other tickets, so both carry `bb_ticket_list`;
   * "frozen 5 min ago" is relative to now, so a frozen ticket is uncacheable.
   */
  public function testHeaderStallSurfacesFollowBlockersAndFreezeAge(): void {
    $this->ticket->setFrozen(TRUE)->save();
    foreach ($this->headerCacheMetadata() as $id => $cache) {
      self::assertContains('bb_ticket_list', $cache['tags'], $id);
      self::assertSame(0, $cache['max-age'], $id);
    }
  }

  /**
   * A ticket that is not frozen keeps the header cacheable.
   */
  public function testUnfrozenHeaderStaysCacheable(): void {
    foreach ($this->headerCacheMetadata() as $id => $cache) {
      self::assertContains('bb_ticket_list', $cache['tags'], $id);
      self::assertNotSame(0, $cache['max-age'], $id);
    }
  }

  /**
   * The description source carries the creator's age on the ticket only.
   *
   * The `subline` slot gets the age as a time element, and the component its
   * max-age. A nested run URL shows its own route description instead of the
   * ticket caption, so it gets no age.
   */
  public function testHeaderDescriptionCarriesTheAgeOnTheTicketOnly(): void {
    $owner = $this->createUser([], 'Ada Lovelace');
    self::assertInstanceOf(UserInterface::class, $owner);
    $this->ticket->set('owner_user_id', $owner->id())
      ->set('created', $this->container->get('datetime.time')->getRequestTime() - 22 * 86400)
      ->save();
    $slot = $this->container->get('plugin.manager.ui_patterns_prop_type')->createInstance('slot');
    self::assertInstanceOf(PropTypeInterface::class, $slot);

    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $source = $this->descriptionSource();
    $element = $source->getValue($slot);
    $times = array_values(array_filter($element, static fn (mixed $part): bool => is_array($part) && ($part['#component'] ?? '') === 'bb_theme:time'));
    self::assertCount(1, $times);
    self::assertSame('3 weeks ago', $times[0]['#props']['label']);
    $age = $times[0]['#cache']['max-age'];
    self::assertGreaterThan(0, $age);
    self::assertSame($age, $element['#cache']['max-age']);
    self::assertSame($age, $source->alterComponent([])['#cache']['max-age']);

    $run = $this->createRun('done', 'plan', 1770003600);
    $this->tabsOn('entity.bb_run.canonical', ['bb_ticket' => $this->ticket, 'bb_run' => $run]);
    $source = $this->descriptionSource();
    self::assertSame([], $source->getValue($slot));
    self::assertSame('This run, with its details and its log.', (string) $source->getValue());
    self::assertSame(Cache::PERMANENT, $source->alterComponent([])['#cache']['max-age']);
  }

  /**
   * The page header shows a ticket's title and its project crumb as text.
   *
   * A title and a project name are typed by people; a tag in them shows as
   * typed, a quote stays inside the hover title and nothing in them runs.
   */
  public function testPageHeaderRendersTitleAndSublineAsText(): void {
    $hostile = 'A <i>tag</i>, a "quote" and <img src=x onerror="window.__bbXss=1">';
    $project = $this->ticket->getProject();
    self::assertNotNull($project);
    $project->set('name', $hostile)->save();
    $this->ticket->set('title', $hostile)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $string = $this->container->get('plugin.manager.ui_patterns_prop_type')->createInstance('string');
    self::assertInstanceOf(PropTypeInterface::class, $string);
    $sources = $this->container->get('plugin.manager.ui_patterns_source');
    $props = [];
    $title = $sources->createInstance('bb_page_title', []);
    self::assertInstanceOf(SourcePluginBase::class, $title);
    $props['title'] = $title->getValue($string);
    $breadcrumb = $sources->createInstance('bb_ticket_breadcrumb', []);
    self::assertInstanceOf(SourcePluginBase::class, $breadcrumb);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $build = ['#type' => 'component', '#component' => 'bb_theme:page_header', '#props' => $props];
    $header = new Crawler((string) $this->container->get('renderer')->renderInIsolation($build));
    $crumb_build = $breadcrumb->getPropValue();
    $crumbs = new Crawler((string) $this->container->get('renderer')->renderInIsolation($crumb_build));

    $node = $header->filter('h1');
    self::assertCount(1, $node);
    self::assertCount(0, $node->filter('i, img'));
    self::assertStringContainsString($hostile, $node->text());
    self::assertStringContainsString($hostile, (string) $node->attr('title'));
    self::assertCount(0, $crumbs->filter('i, img'), 'The project crumb runs nothing.');
    self::assertStringContainsString($hostile, $crumbs->text(), 'The project crumb shows the name as typed.');
  }

  /**
   * A fresh page header description source, on the current route.
   */
  private function descriptionSource(): SourcePluginBase {
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('bb_page_header_description', []);
    self::assertInstanceOf(SourcePluginBase::class, $source);
    return $source;
  }

  /**
   * The `#cache` of both header sources for the fixture ticket.
   *
   * @return array<string, array<string, mixed>>
   *   Cache metadata keyed by source plugin id.
   */
  private function headerCacheMetadata(): array {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $manager = $this->container->get('plugin.manager.ui_patterns_source');
    $metadata = [];
    foreach (['bb_ticket_detail_header', 'bb_page_header_description'] as $id) {
      $source = $manager->createInstance($id, []);
      self::assertInstanceOf(SourcePluginBase::class, $source);
      if ($id === 'bb_ticket_detail_header') {
        $source->setContextValue('entity', $this->ticket);
      }
      $metadata[$id] = $source->alterComponent([])['#cache'];
    }
    return $metadata;
  }

  /**
   * Entity-form placement preserves the form's restrictive cache metadata.
   */
  public function testEntityFormSourcePreservesFormCacheMetadata(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('entity_form', [
      'settings' => ['operation' => 'property'],
    ]);
    self::assertInstanceOf(EntityFormSource::class, $source);
    $source->setContextValue('entity', $this->ticket);
    $build = $source->getPropValue();
    self::assertSame(0, $build['#cache']['max-age']);
    self::assertContains('route', $build['#cache']['contexts']);
    self::assertContains('user', $build['#cache']['contexts']);
    self::assertContains('og_membership_list', $build['#cache']['tags']);
  }

  /**
   * A previously built form validates against the current ticket revision.
   */
  public function testPropertyValidationPreservesChangesSinceTheFormWasBuilt(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $state = new FormState();
    $builder = $this->container->get('entity_type.manager')->getFormObject('bb_ticket', 'property');
    $builder->setEntity($this->ticket);
    $state->setFormObject($builder);
    $form = $builder->buildForm([], $state);
    $state->setValue('assignee_user_id', []);
    $this->ticket->set('title', 'Changed by another editor')->save();
    $this->ticket->set('assignee_user_id', 1)->save();
    $state->setValue('priority', ['2']);
    $state->setValue('title', 'Forged title');
    $state->setValue('state', 'done');
    $state->setValue('project_id', 2147483647);
    $state->setValue('time_spent', 99999);
    $state->setValue('branch_name', 'forged-branch');
    $state->setValue('env_vars', 'FORGED=secret');
    $entity = $builder->buildEntity($form, $state);
    self::assertInstanceOf(BbTicketInterface::class, $entity);
    self::assertSame('Changed by another editor', $entity->label());
    self::assertSame('working', $entity->get('state')->value);
    self::assertEquals(2, $entity->get('priority')->value);
    self::assertEquals(1, $entity->get('assignee_user_id')->target_id);
    self::assertEquals($this->ticket->get('project_id')->target_id, $entity->get('project_id')->target_id);
    foreach (['time_spent', 'branch_name', 'env_vars'] as $field) {
      self::assertSame($this->ticket->get($field)->getValue(), $entity->get($field)->getValue());
    }
  }

  /**
   * The opening snapshot is bound to the ticket and current session.
   */
  public function testPropertySnapshotRejectsTamperingAndCrossTicketReplay(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $state = new FormState();
    $builder = $this->container->get('entity_type.manager')->getFormObject('bb_ticket', 'property');
    $builder->setEntity($this->ticket);
    $state->setFormObject($builder);
    $form = $builder->buildForm([], $state);
    $input = [
      'form_build_id' => $form['#build_id'],
      'property_baseline' => $form['property_baseline']['#default_value'],
      'property_signature' => $form['property_signature']['#default_value'],
    ];
    self::assertEqualsCanonicalizing(
      [
        'assignee_user_id', 'reviewers', 'conductor_id', 'priority',
        'time_estimate', 'ticket_type', 'recipe', 'labels', 'parent_id',
        'blocked_by', 'origin',
      ],
      array_keys(json_decode(base64_decode(strtr($input['property_baseline'], '-_', '+/')), TRUE)),
    );
    $this->container->get('request_stack')->getCurrentRequest()->setMethod('POST');
    $state->setUserInput($input);
    $state->setValue('priority', ['1']);
    $entity = $builder->buildEntity($form, $state);
    self::assertInstanceOf(BbTicketInterface::class, $entity);
    self::assertEquals(1, $entity->get('priority')->value);

    $state->setUserInput(['property_baseline' => '{}'] + $input);
    try {
      $builder->buildEntity($form, $state);
      self::fail('Tampered baseline was accepted.');
    }
    catch (AccessDeniedHttpException $exception) {
      self::assertSame(403, $exception->getStatusCode());
    }

    $other = $this->ticket->createDuplicate();
    $other->save();
    $builder->setEntity($other);
    $state->setUserInput($input);
    $this->expectException(AccessDeniedHttpException::class);
    $builder->buildEntity($form, $state);
  }

  /**
   * A pick on a field someone changed since the page opened writes nothing.
   *
   * The field says so and shows their value; the answer's snapshot holds the
   * stored values, so the next pick on that field saves.
   */
  public function testSameFieldConcurrentEditIsRefused(): void {
    $this->ticket->set('priority', 3)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');
    $this->ticket->set('priority', 2)->save();

    [$form, $state] = $this->postForm($this->ticket, 'property', ['priority' => '1'] + $opening);

    self::assertSame(['priority' => self::REFUSAL], array_map('strval', $state->getErrors()));
    self::assertEquals(2, $this->stored($this->ticket)->get('priority')->value);
    $cell = $this->pickerCell($form, 'priority');
    self::assertSame(['Medium'], array_map('strval', $cell['value_labels']));
    self::assertSame(self::REFUSAL, $cell['status']);
    self::assertTrue($cell['invalid']);

    $answer = [
      'property_baseline' => $form['property_baseline']['#value'],
      'property_signature' => $form['property_signature']['#value'],
    ] + $opening;
    [$saved, $state] = $this->postForm($this->ticket, 'property', ['priority' => '1'] + $answer);

    self::assertSame([], $state->getErrors());
    self::assertEquals(1, $this->stored($this->ticket)->get('priority')->value);
    self::assertSame('Saved', (string) $this->pickerCell($saved, 'priority')['status']);
    self::assertFalse($this->pickerCell($saved, 'priority')['invalid']);
    self::assertSame('', (string) $this->pickerCell($saved, 'labels')['status']);
  }

  /**
   * Picks on different fields by two editors both persist.
   */
  public function testDifferentFieldConcurrentEditsBothPersist(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');
    $this->ticket->set('assignee_user_id', 1)->save();

    [, $state] = $this->postForm($this->ticket, 'property', ['priority' => '1'] + $opening);

    self::assertSame([], $state->getErrors());
    $stored = $this->stored($this->ticket);
    self::assertEquals(1, $stored->get('priority')->value);
    self::assertEquals(1, $stored->get('assignee_user_id')->target_id);
  }

  /**
   * A form that already saved once refuses a field changed since that save.
   */
  public function testSameFieldEditAfterAnEarlierSaveIsRefused(): void {
    $this->ticket->set('priority', 3)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');
    [, $state] = $this->postForm($this->ticket, 'property', ['priority' => '1'] + $opening);
    self::assertSame([], $state->getErrors());
    self::assertTrue($state->has('property_saved'), 'The baseline now lives in the cached form state.');
    $this->ticket->set('priority', 2)->save();

    [$form, $state] = $this->postForm($this->ticket, 'property', ['priority' => '3'] + $opening);

    self::assertSame(['priority' => self::REFUSAL], array_map('strval', $state->getErrors()));
    self::assertEquals(2, $this->stored($this->ticket)->get('priority')->value);
    self::assertSame(self::REFUSAL, $this->pickerCell($form, 'priority')['status']);
  }

  /**
   * A pick of the value someone else just stored is not a conflict.
   *
   * The field holds the pick, so it says "Saved".
   */
  public function testPickOfTheStoredValueIsNotRefused(): void {
    $this->ticket->set('priority', 3)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');
    $this->ticket->set('priority', 2)->save();

    [$form, $state] = $this->postForm($this->ticket, 'property', ['priority' => '2'] + $opening);

    self::assertSame([], $state->getErrors());
    self::assertEquals(2, $this->stored($this->ticket)->get('priority')->value);
    self::assertSame('Saved', (string) $this->pickerCell($form, 'priority')['status']);
    self::assertFalse($this->pickerCell($form, 'priority')['invalid']);
  }

  /**
   * A write landing between validation and save is refused at the field.
   *
   * No exception, nothing overwritten; the answer shows the stored value.
   */
  public function testLateConcurrentEditIsRefusedAtTheField(): void {
    $this->ticket->set('priority', 3)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $builder = $this->container->get('entity_type.manager')->getFormObject('bb_ticket', 'property');
    $builder->setEntity($this->stored($this->ticket));
    $state = new FormState();
    $state->setFormObject($builder);
    $form = $builder->buildForm([], $state);
    $this->container->get('request_stack')->getCurrentRequest()->setMethod('POST');
    $state->setRequestMethod('POST');
    $state->setUserInput([
      'form_build_id' => $form['#build_id'],
      'property_baseline' => $form['property_baseline']['#default_value'],
      'property_signature' => $form['property_signature']['#default_value'],
    ]);
    $state->setValue('priority', ['1']);
    $builder->validateForm($form, $state);
    self::assertSame([], $state->getErrors());
    $state->setValidationComplete();

    $this->ticket->set('priority', 2)->save();
    $builder->submitForm($form, $state);
    $builder->save($form, $state);

    self::assertEquals(2, $this->stored($this->ticket)->get('priority')->value);
    self::assertTrue($state->isRebuilding());
    $answer = $this->container->get('form_builder')->rebuildForm($builder->getFormId(), $state, $form);
    $cell = $this->pickerCell($answer, 'priority');
    self::assertSame(['Medium'], array_map('strval', $cell['value_labels']));
    self::assertSame(self::REFUSAL, $cell['status']);
    self::assertTrue($cell['invalid']);
  }

  /**
   * An answer refused by the project rule still carries the stored snapshot.
   */
  public function testRelationRefusalCarriesTheStoredSnapshot(): void {
    $closed = $this->ticket->createDuplicate()->set('state', 'done');
    $closed->save();
    $this->ticket->set('priority', 3)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');
    $this->ticket->set('priority', 2)->save();

    $input = ['priority' => '3', 'parent_id' => (string) $closed->id()] + $opening;
    [$form, $state] = $this->postForm($this->ticket, 'property', $input);

    self::assertSame(['parent_id'], array_keys($state->getErrors()));
    $snapshot = json_decode(base64_decode(strtr($form['property_baseline']['#value'], '-_', '+/')), TRUE);
    self::assertEquals(2, $snapshot['priority'][0]['value']);
    // The answer keeps Relations open: the person is working in it.
    self::assertTrue($form['inspector']['relations']['#slots']['content']['#props']['open']);
  }

  /**
   * The estimate is an editable property row, first in the effort group.
   *
   * Spent beside it is read-only.
   */
  public function testEstimateIsAnEditableRowAfterPriority(): void {
    $this->ticket->set('time_estimate', 23400)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    // People, classification, execution, then effort; relations are their own
    // block.
    $lists = $form['inspector']['properties']['#slots']['content'];
    self::assertSame('Estimate', (string) $lists[3]['#props']['items'][0]['cells']['label']['value']);
    self::assertSame('rendered', $this->estimateCell($form)['kind']);
    $input = $this->estimateInput((string) $this->container->get('renderer')->renderInIsolation($form));
    self::assertNotNull($input, 'The row carries the estimate input.');
    self::assertSame('6:30', $input->getAttribute('value'));
  }

  /**
   * The Type row shows the ticket's type, capitalised.
   */
  public function testTypeRowShowsTheCapitalisedType(): void {
    $type = $this->container->get('entity_type.manager')->getStorage('bb_term')->create([
      'vid' => 'type',
      'name' => 'feature',
      'workspace_id' => $this->workspace->id(),
    ]);
    $type->save();
    $this->ticket->set('ticket_type', $type->id())->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    self::assertSame(['Feature'], array_map('strval', $this->pickerCell($form, 'ticket_type')['value_labels']));
  }

  /**
   * A document leads with "Latest spec · author · age" and an Open full link.
   */
  public function testDocumentMetaNamesKindAuthorAndAge(): void {
    $reader = $this->createUser(['administer bakers']);
    self::assertInstanceOf(UserInterface::class, $reader);
    $this->container->get('current_user')->setAccount($reader);
    $comment = $this->container->get('entity_type.manager')->getStorage('bb_comment')->create([
      'ticket_id' => $this->ticket->id(),
      'author' => $reader->id(),
      'type' => 'spec',
      'body' => ['value' => 'The spec.', 'format' => 'bb_rich'],
    ]);
    self::assertInstanceOf(BbCommentInterface::class, $comment);
    $comment->save();
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance(
      'bb_comment_document_meta',
      SourcePluginBase::buildConfiguration('content', $definition, [], []),
    );
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $source->setContextValue('entity', $comment);

    $build = $source->getPropValue();

    self::assertStringStartsWith('Latest spec · ', $build['#props']['description']);
    self::assertStringContainsString((string) $comment->get('author_name')->value, $build['#props']['description']);
    self::assertSame('Open full', $build['#slots']['actions']['#props']['links'][0]['title']);
  }

  /**
   * Typed hours are saved in seconds and the row says so; empty clears.
   */
  public function testEstimateSavesTypedHoursAndClears(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $opening = $this->openForm($this->ticket, 'property');

    [$form, $state] = $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => '6:30']]] + $opening);

    self::assertSame([], $state->getErrors());
    self::assertEquals(23400, $this->stored($this->ticket)->get('time_estimate')->value);
    self::assertStringContainsString('Saved', $this->renderedEstimate($form));

    $opening = $this->openForm($this->ticket, 'property');
    [, $state] = $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => '']]] + $opening);

    self::assertSame([], $state->getErrors());
    self::assertTrue($this->stored($this->ticket)->get('time_estimate')->isEmpty());
  }

  /**
   * Text that is no duration is refused at the row; nothing is saved.
   */
  public function testInvalidEstimateIsRefusedAtTheRow(): void {
    $this->ticket->set('time_estimate', 3600)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    foreach (['abc', '6:75', '-1'] as $typed) {
      $opening = $this->openForm($this->ticket, 'property');

      [$form, $state] = $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => $typed]]] + $opening);

      self::assertSame(['time_estimate][0][value'], array_keys($state->getErrors()), $typed);
      self::assertEquals(3600, $this->stored($this->ticket)->get('time_estimate')->value, $typed);
      $html = $this->renderedEstimate($form);
      self::assertStringContainsString('Enter whole hours or hours:minutes', $html, $typed);
      self::assertSame($typed, $this->estimateInput($html)?->getAttribute('value'), 'The typed text stays for correction.');
    }
  }

  /**
   * Saving another property keeps an estimate finer than the shown minutes.
   */
  public function testOtherSaveKeepsSecondsBelowTheShownMinutes(): void {
    $this->ticket->set('time_estimate', 23430)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');

    $input = ['priority' => '1', 'time_estimate' => [['value' => '6:30']]] + $opening;
    [, $state] = $this->postForm($this->ticket, 'property', $input);

    self::assertSame([], $state->getErrors());
    self::assertEquals(1, $this->stored($this->ticket)->get('priority')->value);
    self::assertEquals(23430, $this->stored($this->ticket)->get('time_estimate')->value);
  }

  /**
   * Typed 0 clears an estimate below a minute; the untouched 0:00 keeps it.
   */
  public function testTypedZeroClearsSecondsBelowOneMinute(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    foreach (['0:00' => 30, '0' => NULL] as $typed => $expected) {
      $this->ticket->set('time_estimate', 30)->save();
      $opening = $this->openForm($this->ticket, 'property');

      [, $state] = $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => (string) $typed]]] + $opening);

      self::assertSame([], $state->getErrors(), (string) $typed);
      self::assertEquals($expected, $this->stored($this->ticket)->get('time_estimate')->value, (string) $typed);
    }
  }

  /**
   * An estimate someone changed since the page opened is not overwritten.
   */
  public function testEstimateChangedMeanwhileIsRefused(): void {
    $this->ticket->set('time_estimate', 3600)->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $opening = $this->openForm($this->ticket, 'property');
    $this->ticket->set('time_estimate', 7200)->save();

    [$form, $state] = $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => '6:30']]] + $opening);

    self::assertSame(['time_estimate' => self::REFUSAL], array_map('strval', $state->getErrors()));
    self::assertEquals(7200, $this->stored($this->ticket)->get('time_estimate')->value);
    self::assertStringContainsString(self::REFUSAL, $this->renderedEstimate($form));
  }

  /**
   * Without edit access to the field the estimate is shown, not offered.
   *
   * A forged value in the POST is ignored.
   */
  public function testEstimateIsReadOnlyWithoutFieldEditAccess(): void {
    $this->ticket->set('time_estimate', 23400)->save();
    $this->container->get('state')->set('bb_property_access_test.denied', ['edit' => ['time_estimate']]);
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    self::assertSame(['kind' => 'text', 'value' => '6 h 30 min'], $this->estimateCell($form));
    self::assertNull($this->estimateInput((string) $this->container->get('renderer')->renderInIsolation($form)));

    $opening = $this->openForm($this->ticket, 'property');
    $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => '1:00']]] + $opening);
    self::assertEquals(23400, $this->stored($this->ticket)->get('time_estimate')->value);
  }

  /**
   * An unset estimate reads as a faint None; Effort holds the spent time only.
   */
  public function testUnsetEstimateReadsDashAndEffortHoldsSpentOnly(): void {
    $estimate = NULL;
    foreach ($this->propertiesItems() as $item) {
      if ((string) ($item['cells']['label']['value'] ?? '') === 'Estimate') {
        $estimate = $item['cells']['value'];
      }
    }
    self::assertSame(['kind' => 'text', 'value' => 'None', 'emphasis' => 'faint'], $estimate);

    $this->ticket->set('time_estimate', 23400)->save();
    $rows = $this->container->get('bb_core.ticket_inspector_rows');
    self::assertSame([], $rows->groupBlock('effort', $rows->build($this->ticket)), 'Effort holds Spent only.');
  }

  /**
   * The origin is an editable Properties row holding the stored URL.
   */
  public function testOriginIsAnEditableRow(): void {
    $this->ticket->set('origin', 'https://github.com/acme/app/issues/7')->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    self::assertSame('rendered', $this->estimateCell($form, 'Origin')['kind']);
    $input = $this->estimateInput((string) $this->container->get('renderer')->renderInIsolation($form), 'origin');
    self::assertNotNull($input, 'The row carries the origin input.');
    self::assertSame('https://github.com/acme/app/issues/7', $input->getAttribute('value'));
  }

  /**
   * A typed URL is saved trimmed and the row says so; empty clears.
   */
  public function testOriginSavesTrimmedAndClears(): void {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $opening = $this->openForm($this->ticket, 'property');

    [$form, $state] = $this->postForm($this->ticket, 'property', ['origin' => [['value' => ' https://github.com/acme/app/issues/7 ']]] + $opening);

    self::assertSame([], $state->getErrors());
    self::assertSame('https://github.com/acme/app/issues/7', $this->stored($this->ticket)->get('origin')->value);
    self::assertStringContainsString('Saved', $this->renderedEstimate($form, 'Origin'));

    $opening = $this->openForm($this->ticket, 'property');
    [, $state] = $this->postForm($this->ticket, 'property', ['origin' => [['value' => '']]] + $opening);

    self::assertSame([], $state->getErrors());
    self::assertTrue($this->stored($this->ticket)->get('origin')->isEmpty());
  }

  /**
   * Text that is no http(s) URL is refused at the row; nothing is saved.
   */
  public function testInvalidOriginIsRefusedAtTheRow(): void {
    $this->ticket->set('origin', 'https://github.com/acme/app/issues/7')->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    foreach (['ftp://x.example/1', 'javascript:alert(1)', '#19'] as $typed) {
      $opening = $this->openForm($this->ticket, 'property');

      [$form, $state] = $this->postForm($this->ticket, 'property', ['origin' => [['value' => $typed]]] + $opening);

      self::assertSame(['origin][0][value'], array_keys($state->getErrors()), $typed);
      self::assertSame('https://github.com/acme/app/issues/7', $this->stored($this->ticket)->get('origin')->value, $typed);
      $html = $this->renderedEstimate($form, 'Origin');
      self::assertStringContainsString('Enter a full http or https URL.', $html, $typed);
      self::assertSame($typed, $this->estimateInput($html, 'origin')?->getAttribute('value'), 'The typed text stays for correction.');
    }
  }

  /**
   * An older unchecked origin left as it is does not block other properties.
   */
  public function testUnchangedLegacyOriginDoesNotBlockOtherProperties(): void {
    $this->ticket->set('origin', '#19')->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $opening = $this->openForm($this->ticket, 'property');

    [, $state] = $this->postForm($this->ticket, 'property', ['priority' => '1', 'origin' => [['value' => '#19']]] + $opening);

    self::assertSame([], $state->getErrors());
    self::assertEquals(1, $this->stored($this->ticket)->get('priority')->value);
    self::assertSame('#19', $this->stored($this->ticket)->get('origin')->value);
  }

  /**
   * Without edit access to the field the origin is shown, not offered.
   *
   * A forged value in the POST is ignored.
   */
  public function testOriginIsReadOnlyWithoutFieldEditAccess(): void {
    $this->ticket->set('origin', 'https://github.com/acme/app/issues/7')->save();
    $this->container->get('state')->set('bb_property_access_test.denied', ['edit' => ['origin']]);
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    self::assertSame(['kind' => 'text', 'value' => 'https://github.com/acme/app/issues/7'], $this->estimateCell($form, 'Origin'));
    self::assertNull($this->estimateInput((string) $this->container->get('renderer')->renderInIsolation($form), 'origin'));

    $opening = $this->openForm($this->ticket, 'property');
    $this->postForm($this->ticket, 'property', ['origin' => [['value' => 'https://evil.example/1']]] + $opening);
    self::assertSame('https://github.com/acme/app/issues/7', $this->stored($this->ticket)->get('origin')->value);
  }

  /**
   * A Properties row's value cell in an answered property form.
   *
   * @param array<string, mixed> $form
   *   The answered form.
   * @param string $label
   *   The row label.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function estimateCell(array $form, string $label = 'Estimate'): array {
    foreach (self::blockItems($form['inspector']) as $item) {
      if ((string) ($item['cells']['label']['value'] ?? '') === $label) {
        return $item['cells']['value'];
      }
    }
    self::fail("The Properties have no $label row.");
  }

  /**
   * A Properties row's rendered value cell, in the site's theme.
   *
   * @param array<string, mixed> $form
   *   The answered form.
   * @param string $label
   *   The row label.
   */
  private function renderedEstimate(array $form, string $label = 'Estimate'): string {
    // The status is the input templates', which only the active theme uses.
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->container->get('theme.manager')->resetActiveTheme();
    $markup = $this->estimateCell($form, $label)['markup'] ?? [];
    return (string) $this->container->get('renderer')->renderInIsolation($markup);
  }

  /**
   * The input of this field in this markup, if any.
   */
  private function estimateInput(string $html, string $field = 'time_estimate'): ?\DOMElement {
    $document = new \DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $inputs = (new \DOMXPath($document))->query('//input[@name="' . $field . '[0][value]"]');
    $input = $inputs === FALSE ? NULL : $inputs->item(0);
    return $input instanceof \DOMElement ? $input : NULL;
  }

  /**
   * Opens an entity form on GET, as the page does.
   *
   * @return array<string, string>
   *   The hidden inputs the browser posts back.
   */
  private function openForm(EntityInterface $entity, string $operation): array {
    $this->container->get('request_stack')->getCurrentRequest()->setMethod('GET');
    $form = $this->container->get('entity.form_builder')->getForm($this->stored($entity), $operation);
    // The rendered token is a placeholder the page replaces with this value.
    $input = [
      'form_id' => $form['#form_id'],
      'form_token' => $this->container->get('csrf_token')->get($form['#token']),
    ];
    foreach (['form_build_id', 'property_baseline', 'property_signature'] as $name) {
      $input[$name] = $form[$name]['#value'];
    }
    return $input;
  }

  /**
   * Posts an entity form through the form builder, as the browser does.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The routed entity.
   * @param string $operation
   *   The form operation.
   * @param array<string, mixed> $input
   *   The posted input.
   *
   * @return array{0: array<string, mixed>, 1: \Drupal\Core\Form\FormStateInterface}
   *   The answered form and its state.
   */
  private function postForm(EntityInterface $entity, string $operation, array $input): array {
    $this->container->get('request_stack')->getCurrentRequest()->setMethod('POST');
    $builder = $this->container->get('entity_type.manager')->getFormObject($entity->getEntityTypeId(), $operation);
    $builder->setEntity($this->stored($entity));
    $state = new FormState();
    // A new request: core remembers a failed validation in a static flag.
    $state->clearErrors();
    $state->setUserInput($input);
    $form = $this->container->get('form_builder')->buildForm($builder, $state);
    return [$form, $state];
  }

  /**
   * The entity as stored now.
   */
  private function stored(EntityInterface $entity): ContentEntityInterface {
    $stored = $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
    self::assertInstanceOf(ContentEntityInterface::class, $stored);
    return $stored;
  }

  /**
   * The Details picker cell of one field in an answered property form.
   *
   * @param array<string, mixed> $form
   *   The answered form.
   * @param string $field
   *   The field name.
   *
   * @return array<string, mixed>
   *   The picker cell.
   */
  private function pickerCell(array $form, string $field): array {
    foreach (self::blockItems($form['inspector']) as $item) {
      if (($item['cells']['value']['name'] ?? NULL) === $field) {
        return $item['cells']['value'] + ['status' => NULL, 'invalid' => NULL];
      }
    }
    self::fail(sprintf('The Details have no %s picker.', $field));
  }

  /**
   * Display Builder places one property entity form inside the inspector.
   */
  public function testDisplayPlacesOnePropertyFormDirectlyInInspector(): void {
    $display = Yaml::decode((string) file_get_contents(
      dirname(DRUPAL_ROOT) . '/recipes/bakers/config/core.entity_view_display.bb_ticket.bb_ticket.full.yml',
    ));
    $canvas = $display['third_party_settings']['display_builder']['sources'][0];
    self::assertSame('bb_theme:canvas', $canvas['source']['component']['component_id']);

    $inspector = $canvas['source']['component']['slots']['inspector']['sources'][0];
    self::assertSame('bb_theme:inspector', $inspector['source']['component']['component_id']);
    $sources = $inspector['source']['component']['slots']['rows']['sources'];
    self::assertSame(
      [
        'zone_reviews', 'ticket_addons_card', 'ticket_properties',
        'ticket_property_group_code', 'ticket_billing_group',
      ],
      array_column($sources, 'node_id'),
      'The Reviews block, the add-on card, the editable Properties, Links and Relations, then the read-only blocks.',
    );
    $card = $sources[array_search('ticket_addons_card', array_column($sources, 'node_id'), TRUE)];
    self::assertSame('bb_ticket_addons', $card['source_id']);
    self::assertSame(['entity' => 'entity'], $card['source']['context_mapping']);
    self::assertTrue($inspector['source']['component']['props']['surface']['source']['value'], 'The rail is a surface.');
    self::assertSame(
      ['property'],
      array_map(
        static fn(array $source): string => (string) $source['source']['operation'],
        array_values(array_filter(
          $sources,
          static fn(array $source): bool => $source['source_id'] === 'entity_form',
        )),
      ),
    );
  }

  /**
   * The property route uses core's entity form controller and access gate.
   */
  public function testPropertyRouteUsesTheEntityFormOperation(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('entity.bb_ticket.property_form');
    self::assertSame('bb_ticket.property', $route->getDefault('_entity_form'));
    self::assertSame('bb_ticket.update', $route->getRequirement('_entity_access'));
  }

  /**
   * The add, edit and delete routes are untouched by the provider.
   *
   * The negative control for the assertion above: a provider that replaced
   * every route's defaults would satisfy it too, and the forms are not this
   * ticket's.
   */
  public function testTheFormRoutesAreLeftAlone(): void {
    $provider = $this->container->get('router.route_provider');
    foreach (['add_form', 'edit_form', 'delete_form'] as $rel) {
      $route = $provider->getRouteByName('entity.bb_ticket.' . $rel);
      self::assertNull(
        $route->getDefault('_controller'),
        sprintf('entity.bb_ticket.%s still renders its form.', $rel),
      );
      self::assertNotNull($route->getDefault('_entity_form'));
    }
  }

  /**
   * The canvas main holds four zones and no comment list.
   *
   * Description, Acceptance criteria, Runs and Documents; a closed ticket's
   * Result leads them.
   */
  public function testTheCanvasMainContainsTheTicketBody(): void {
    $main = $this->canvasSlots()['main'];

    self::assertCount(4, $this->findComponents($main, 'bb_theme:zone'));
    self::assertCount(0, $this->findComponents($main, 'bb_theme:collapsible'));
  }

  /**
   * The flow is the ticket's OWN workflow, with its current state marked.
   *
   * Never a hard-coded list — the component says so of itself: the chain is
   * read from the workflow definition, so a state added there shows here.
   */
  public function testTheFlowIsTheTicketsWorkflowWithItsCurrentState(): void {
    $flow = $this->stateFlowOf(['#slots' => ['flow' => $this->bandPart('flow')]]);

    self::assertSame('bb_theme:state-flow', $flow['#component']);
    self::assertSame(
      ['qualification', 'plan', 'working', 'review', 'done', 'cancelled'],
      $flow['#props']['states'],
      'The states are bb_work\'s, in the order the workflow declares them.',
    );
    self::assertSame('working', $flow['#props']['current']);
  }

  /**
   * A ticket whose `state` was never set still renders, without a chain.
   *
   * `BbTicket::getState()` asserts its return type rather than returning
   * NULL, so the header source must inspect the field before asking for state.
   */
  public function testTicketWithoutStateStillRenders(): void {
    $this->ticket->set('state', NULL);
    $this->ticket->save();

    $flow = $this->bandPart('flow');
    self::assertNotSame(
      'bb_theme:state-flow',
      $flow['#component'] ?? NULL,
      'No state, no chain — and no fatal.',
    );
    self::assertNotSame('', $this->renderScreen(), 'The screen still renders.');
  }

  /**
   * The inspector has no Links group: links sit under the title instead.
   */
  public function testInspectorHasNoLinksGroup(): void {
    $this->giveTheTicketItsLinks();
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    self::assertSame(['properties', 'relations'], Element::children($form['inspector']));
    self::assertFalse($form['inspector']['relations']['#slots']['content']['#props']['open'], 'Relations starts collapsed.');
  }

  /**
   * Relations holds Parent, Blocked by and Origin only: no children list.
   */
  public function testInspectorNoLongerListsChildren(): void {
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');

    $content = $form['inspector']['relations']['#slots']['content']['#slots']['content'];
    self::assertNotContains('view', array_column($content, '#type'), 'No sub-tickets view.');
    self::assertCount(1, $content, 'One list: Parent, Blocked by, Origin.');
  }

  /**
   * Every row's label cell is a faint `text` cell — the rail's quiet column.
   */
  public function testEveryRowLabelIsFaintTextCell(): void {
    foreach ($this->inspectorItems() as $item) {
      self::assertSame('text', $item['cells']['label']['kind']);
      self::assertSame('faint', $item['cells']['label']['emphasis']);
    }
  }

  /**
   * The rail carries NO `state`, and nothing here offers to write it.
   *
   * It lives in the band's `state-flow`, read-only. The human removed the
   * transition surface at BB-335's second review gate and ruled it out again
   * for this ticket, so `state` is not an inline picker here — which is a
   * different statement from "the picker is disabled".
   */
  public function testStateIsNotAnInspectorRow(): void {
    $items = $this->inspectorItems();

    $labels = array_map(
      static fn(array $item): string => (string) $item['cells']['label']['value'],
      $items,
    );
    self::assertNotContains('State', $labels);

    foreach ($items as $item) {
      foreach ($item['cells'] as $cell) {
        self::assertNotSame(
          'meta-state',
          $cell['picker_id'] ?? NULL,
          'No cell in the rail is a state picker.',
        );
      }
    }
  }

  /**
   * More settings keep only the fields the Properties cannot edit.
   */
  public function testMoreSettingsOfferOnlyTheExceptionFields(): void {
    $display = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . '/recipes/bakers/config/core.entity_form_display.bb_ticket.bb_ticket.settings.yml'));
    self::assertEqualsCanonicalizing(['title', 'description', 'env_vars'], array_keys($display['content']));
  }

  /**
   * Only the approved properties are editable, each with an empty choice.
   */
  public function testTheFourPropertiesAreIdentifiedAndClearable(): void {
    $display = $this->container->get('entity_type.manager')->getStorage('entity_form_display')->load('bb_ticket.bb_ticket.property');
    self::assertEqualsCanonicalizing(
      [
        'assignee_user_id', 'reviewers', 'conductor_id', 'priority',
        'time_estimate', 'ticket_type', 'recipe', 'labels', 'parent_id',
        'blocked_by', 'origin',
      ],
      array_keys($display->getComponents()),
    );
    self::assertEquals(
      [
        'assignee_user_id' => 'Unassigned',
        'reviewers' => 'No reviewers',
        'conductor_id' => 'No runner',
        'priority' => 'No priority',
        'ticket_type' => 'No type',
        'recipe' => 'No recipe',
        'labels' => 'No labels',
        'parent_id' => 'No parent',
        'blocked_by' => 'Nothing blocking',
      ],
      array_map(
        static fn(array $component): string => $component['settings']['clear_label'],
        array_filter($display->getComponents(), static fn(array $component): bool => $component['type'] === 'bb_picker'),
      ),
    );
  }

  /**
   * Read access does not expose inline editing without update access.
   */
  public function testInspectorPropertiesAreReadOnlyWithoutUpdateAccess(): void {
    $account = $this->createUser(['view bb_ticket']);
    self::assertInstanceOf(UserInterface::class, $account);
    $this->container->get('current_user')->setAccount($account);
    self::assertFalse($this->ticket->access('update'));
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('entity_form', [
      'settings' => ['operation' => 'property'],
    ]);
    self::assertInstanceOf(EntityFormSource::class, $source);
    $source->setContextValue('entity', $this->ticket);
    $form = $source->getPropValue();
    self::assertSame('bb_theme:zone', $form['readonly']['properties']['#component']);
    self::assertSame('bb_theme:zone', $form['readonly']['relations']['#component']);
    self::assertCount(12, self::blockItems($form['readonly']), 'Nine property rows and three relations.');
    self::assertFalse($form['actions']['submit']['#access']);
    $ordinary = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('entity_form', [
      'settings' => ['operation' => 'default'],
    ]);
    self::assertInstanceOf(EntityFormSource::class, $ordinary);
    $ordinary->setContextValue('entity', $this->ticket);
    self::assertArrayNotHasKey('#form_id', $ordinary->getPropValue());
    foreach (array_slice(self::blockItems($form['readonly']), 0, 5) as $item) {
      self::assertSame('text', $item['cells']['value']['kind'] ?? NULL, (string) ($item['cells']['label']['value'] ?? ''));
    }
    $html = $this->renderScreen();
    self::assertStringNotContainsString('data-form-save', $html);
    foreach (['Assignee', 'Reviewers', 'Runner', 'Priority', 'Type', 'Recipe', 'Labels', 'Spent'] as $label) {
      self::assertStringContainsString($label, $html);
    }
    $this->container->get('request_stack')->getCurrentRequest()->setMethod('POST');
    $this->expectException(AccessDeniedHttpException::class);
    $source->getPropValue();
  }

  /**
   * Property forms obtain real options and defaults from their fields.
   */
  public function testPropertyFormsCarryRealOptionsAndCurrentValues(): void {
    $this->enrichTheTicket();
    $display = $this->container->get('entity_type.manager')->getStorage('entity_form_display')->load('bb_ticket.bb_ticket.property');
    $display->setComponent('priority', ['type' => 'options_select', 'weight' => 2])->save();
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $form = $this->container->get('entity.form_builder')->getForm($this->ticket, 'property');
    self::assertSame('select', $form['priority']['widget']['#type']);
    self::assertEquals([2], $form['priority']['widget']['#default_value']);
    self::assertArrayHasKey(1, $form['priority']['widget']['#options']);
    self::assertArrayHasKey(3, $form['priority']['widget']['#options']);
    foreach (['assignee_user_id', 'reviewers', 'conductor_id', 'labels'] as $field) {
      self::assertSame('bb_picker_value', $form[$field]['widget']['#type']);
      self::assertNotEmpty($form[$field]['widget']['#pre_render']);
    }
  }

  /**
   * The read-only rows carry the cell kind the scene fixes for each.
   */
  public function testTheReadOnlyRowsCarryTheScenesCellKinds(): void {
    $this->enrichTheTicket();
    $kinds = [];
    foreach ($this->inspectorItems() as $item) {
      $kinds[(string) $item['cells']['label']['value']] = $item['cells']['value']['kind'];
    }

    self::assertSame(
      [
        'Stall' => 'badge',
        'Created by' => 'text',
        'Runs' => 'badge',
        'Estimate' => 'text',
        'Spent' => 'text',
        'Branch' => 'mono',
        'Base branch' => 'mono',
        'Environments' => 'text',
        'Env vars' => 'masked',
        'Parent' => 'badge',
        'Blocked by' => 'badge',
        'Origin' => 'text',
        'Referenced' => 'badge',
      ],
      array_diff_key($kinds, array_flip(['Assignee', 'Reviewers', 'Runner', 'Priority', 'Type', 'Recipe', 'Labels'])),
    );
  }

  /**
   * Collapsed, the Code group reads "branch · base".
   */
  public function testTheCodeGroupSummarisesBranchAndBase(): void {
    $this->enrichTheTicket();
    $rows = $this->container->get('bb_core.ticket_inspector_rows');
    $built = $rows->build($this->ticket);
    $base = (string) $this->ticket->get('base_branch')->value;
    self::assertNotSame('', $base);
    self::assertSame('feat/bb-142-detail · ' . $base, $rows->groupSummary('code', $built));
    self::assertSame('feat/bb-142-detail · ' . $base, $rows->groupBlock('code', $built)['#props']['summary']);
  }

  /**
   * Created by names the creator with the ticket's age.
   */
  public function testCreatedByCarriesTheTicketsAge(): void {
    $owner = $this->createUser([], 'Ada Lovelace');
    self::assertInstanceOf(UserInterface::class, $owner);
    // A day over three weeks, so a daylight-saving shift cannot make it two.
    $this->ticket->set('owner_user_id', $owner->id())
      ->set('created', $this->container->get('datetime.time')->getRequestTime() - 22 * 86400)
      ->save();
    $values = [];
    foreach ($this->inspectorItems() as $item) {
      $values[(string) $item['cells']['label']['value']] = $item['cells']['value'];
    }

    self::assertSame('text', $values['Created by']['kind']);
    self::assertSame('Ada Lovelace · 3 weeks ago', (string) $values['Created by']['value']);
  }

  /**
   * An EMPTY reference row degrades to a faint None rather than a blank mono.
   *
   * The scene's long-handoff variant is where this is visible: the same four
   * rows that are `mono` on a filled ticket render as faint `text` em-dashes on
   * one with no parent, no children and no blockers.
   */
  public function testEmptyReferenceRowsRenderFaintDash(): void {
    $kinds = [];
    foreach ($this->inspectorItems() as $item) {
      $kinds[(string) $item['cells']['label']['value']] = $item['cells']['value'];
    }

    foreach (['Parent', 'Blocked by', 'Referenced', 'Environments'] as $row) {
      self::assertSame('text', $kinds[$row]['kind'], sprintf('%s degrades to text.', $row));
      self::assertSame('None', $kinds[$row]['value']);
      self::assertSame('faint', $kinds[$row]['emphasis']);
    }
  }

  /**
   * The `env_vars` row masks its value and badges its `origin`.
   *
   * MASKING IS STRUCTURAL, NOT COSMETIC: the value never enters the render
   * array at all, so there is nothing in the markup to reveal. The provenance
   * is carried by the badge's WORDS rather than by its colour — both quiet
   * tones render identically, which is the rule that a state must never be
   * conveyed by colour alone.
   */
  public function testEnvVarsRendersMaskedWithAnOriginBadge(): void {
    $this->enrichTheTicket();
    $cells = $this->inspectorRow('Env vars');

    self::assertSame('mono', $cells['key']['kind']);
    self::assertSame('BB_TARGET', $cells['key']['value']);
    self::assertSame('masked', $cells['value']['kind']);
    self::assertFalse($cells['value']['revealed']);
    self::assertArrayNotHasKey(
      'value',
      $cells['value'],
      'A masked cell carries NO value — masking is structural.',
    );
    self::assertSame('badge', $cells['origin']['kind']);
    self::assertSame('own', $cells['origin']['label']);
    self::assertSame('neutral', $cells['origin']['tone']);
  }

  /**
   * An env var the ticket inherits is badged `inherited`, not `own`.
   *
   * The negative control for the badge: without it, a builder that hard-coded
   * `own` would pass the assertion above.
   */
  public function testAnInheritedEnvVarIsBadgedInherited(): void {
    $parent = $this->container->get('entity_type.manager')->getStorage('bb_ticket')
      ->create([
        'workflow' => 'bb_work',
        'title' => 'Parent',
        'state' => 'working',
        'project_id' => $this->ticket->get('project_id')->target_id,
        'env_vars' => "INHERITED_KEY=secret\n",
      ]);
    $parent->save();
    $this->ticket->set('parent_id', $parent->id());
    $this->ticket->save();

    $cells = $this->inspectorRow('Env vars');
    self::assertSame('INHERITED_KEY', $cells['key']['value']);
    self::assertSame('inherited', $cells['origin']['label']);
  }

  /**
   * The RENDERED rail shows the values — not merely keys that were set.
   *
   * Both display_builder and SDC drop an invalid prop SILENTLY, so an assertion
   * that a key exists in the build proves nothing about what a reader sees.
   * This one reads the markup.
   */
  public function testTheInspectorRendersItsValues(): void {
    $this->enrichTheTicket();
    $html = $this->renderScreen();

    foreach ([
      'Assignee', 'Reviewers', 'Runner', 'Priority', 'Labels', 'Estimate',
      'Branch', 'Base branch', 'Environments', 'Env vars', 'Parent',
      'Blocked by', 'Referenced',
    ] as $label) {
      self::assertStringContainsString($label, $html, sprintf('The %s row is visible.', $label));
    }

    self::assertStringContainsString('feat/bb-142-detail', $html, 'The branch name renders.');
    self::assertStringContainsString('develop', $html, 'The base branch renders.');
    self::assertStringContainsString('BB_TARGET', $html, 'The env var KEY renders.');
    self::assertStringContainsString('Marieke van Dijk', $html, 'The assignee renders.');
    self::assertStringContainsString('value="4:00"', $html, 'The estimate is offered in hours and minutes.');
    // THE PROVENANCE BADGE, READ OFF THE MARKUP AND NOT OFF THE CELL. The
    // origin cell is the one composed component in the rail, and SDC drops an
    // invalid prop set by refusing the whole render — so the word has to be
    // found inside `badge`'s own label span rather than anywhere in the page,
    // where `own` is a substring of half the theme's class names.
    self::assertStringContainsString(
      '<span data-badge-label>own</span>',
      $html,
      'The env-var provenance badge reaches the markup.',
    );
    // THE PICKERS' TRIGGERS, likewise: each names a real sprite, and an absent
    // or unknown icon is the one thing that stops a picker cell rendering.
    foreach (['assignee_user_id', 'reviewers', 'conductor_id', 'priority', 'labels'] as $field) {
      self::assertStringContainsString('data-option-picker-name="' . $field . '"', $html, sprintf('The %s widget renders.', $field));
    }
  }

  /**
   * The env var's VALUE never reaches the markup.
   *
   * The half of masking that a "renders the key" assertion cannot show.
   */
  public function testTheEnvVarValueNeverReachesTheMarkup(): void {
    $this->enrichTheTicket();

    self::assertStringNotContainsString(
      'super-secret-value',
      $this->renderScreen(),
      'A masked value is absent from the render array, so it cannot be in the markup.',
    );
  }

  /**
   * The screen leads its tab row with Overview, then Testing, Comments, Runs.
   *
   * Measured on the render path rather than on the handler list: the row is
   * drawn by `local_tasks_block` from whatever the local-task manager answers
   * for this route. Activity is bb_activity's tab and that module is off here.
   */
  public function testTheScreenHasTheTicketTabRow(): void {
    self::assertSame(
      [
        'entity.bb_ticket.canonical',
        'view.ticket_testing.testing',
        'view.ticket_comments.comments',
        'view.ticket_runs.runs',
      ],
      $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]),
      'The ticket screen leads with Overview, then Testing, Comments and Runs.',
    );
  }

  /**
   * The removal is scoped: the team screen still has its tab row.
   *
   * Without this the assertion above also passes against a shell that lost
   * `local_tasks_block` altogether, which would be a regression on every screen
   * that has faces on purpose.
   */
  public function testTheTeamScreenKeepsItsTabs(): void {
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')
      ->create(['name' => 'Platform Crew', 'workspace_id' => $this->workspace->id()]);
    $team->save();

    $tabs = $this->tabsOn('entity.bb_team.canonical', ['bb_team' => $team]);
    self::assertSame(
      [
        'entity.bb_team.canonical',
        'bb_core.bb_team.stats',
        'view.projects.team_projects_page',
        'view.tickets.team_tickets',
        'view.runs.team_runs',
        'bb_core.bb_team.members',
        'bb_core.bb_team.settings',
        'view.worklog.team',
      ],
      $tabs,
      'A team is an entity place with six faces, plus Time, and keeps its tab row.',
    );
  }

  /**
   * The screen offers interventions, never workflow steps.
   *
   * The screen used to read state and write none (BB-335). AI agents drive
   * the workflow, so BB-588 adds only interventions: in the page header's More
   * menu, each opening its confirmation in the overlay. No transition button,
   * state widget or state field reaches the markup.
   */
  public function testTheScreenOffersInterventionsNotWorkflowSteps(): void {
    $actions = $this->headerActions();
    $html = $this->renderScreen() . $actions;

    // Billing saves through its own form; one form owns the property widgets.
    self::assertSame(1, preg_match_all('#<form[^>]*action="[^"]*/property"#', $html), 'One form owns the property widgets.');
    self::assertMatchesRegularExpression('#data-hx-get="[^"]*/ticket/[^"/]+/action\?[^"]*_wrapper_format=island_dialog#', $actions, 'Cancel ticket opens its confirmation dialog.');
    // Edit needs the edit route's access, which this fixture does not grant;
    // the browser suite asserts it.
    // Copy link is for every reader; Cancel ticket ends the menu, in red.
    self::assertSame(['Freeze ticket', 'Copy link', 'Cancel ticket'], $this->headerActionLabels($actions));
    self::assertStringContainsString('text-state-unassigned-ink', $actions, 'Cancel ticket is the danger item.');
    self::assertStringNotContainsString('bb_transition_', $html);
    self::assertDoesNotMatchRegularExpression('#\+ \d+ empty#', $html, 'Empty rows are left out, not counted.');
    self::assertStringNotContainsString('state_machine_buttons', $html);
    self::assertStringNotContainsString('name="state', $html);
    self::assertStringNotContainsString('/property/state', $html);
  }

  /**
   * A closed ticket offers only estimate and origin inline, and no Cancel.
   */
  public function testClosedTicketsOfferOnlyEstimateAndOrigin(): void {
    $this->ticket->set('state', 'done')->save();
    self::assertTrue($this->ticket->isClosed());
    $closed_date = $this->stored($this->ticket)->get('closed_date')->value;
    foreach (['assignee_user_id', 'reviewers', 'conductor_id', 'priority', 'labels', 'title', 'description'] as $field) {
      self::assertFalse($this->ticket->get($field)->access('edit'), $field . ' is frozen.');
    }
    $html = $this->renderScreen();
    self::assertStringNotContainsString('data-option-picker-name', $html, 'No property renders as a picker.');
    self::assertSame(['Copy link'], $this->headerActionLabels($this->headerActions()), 'No Edit, Cancel or freeze; the link stays copyable.');
    self::assertStringContainsString('Assignee', $html);

    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $form = $this->container->get('entity.form_builder')->getForm($this->stored($this->ticket), 'property');
    self::assertSame('rendered', $this->estimateCell($form)['kind']);
    self::assertSame('rendered', $this->estimateCell($form, 'Origin')['kind']);
    $markup = (string) $this->container->get('renderer')->renderInIsolation($form);
    self::assertNotNull($this->estimateInput($markup), 'The estimate stays editable.');
    self::assertNotNull($this->estimateInput($markup, 'origin'), 'The origin stays editable.');

    $opening = $this->openForm($this->ticket, 'property');
    [, $state] = $this->postForm($this->ticket, 'property', ['time_estimate' => [['value' => '6:30']]] + $opening);
    self::assertSame([], $state->getErrors());
    $opening = $this->openForm($this->ticket, 'property');
    [, $state] = $this->postForm($this->ticket, 'property', ['origin' => [['value' => 'https://github.com/acme/app/issues/7']]] + $opening);
    self::assertSame([], $state->getErrors());

    $stored = $this->stored($this->ticket);
    self::assertEquals(23400, $stored->get('time_estimate')->value);
    self::assertSame('https://github.com/acme/app/issues/7', $stored->get('origin')->value);
    self::assertSame('done', $stored->get('state')->value);
    self::assertSame($closed_date, $stored->get('closed_date')->value);
  }

  /**
   * A view-only reader gets a closed ticket's estimate and origin read-only.
   */
  public function testClosedTicketsOfferNothingWithoutUpdateAccess(): void {
    $this->ticket->set('state', 'done')->set('time_estimate', 23400)->save();
    $account = $this->createUser(['view bb_ticket']);
    self::assertInstanceOf(UserInterface::class, $account);
    $this->container->get('current_user')->setAccount($account);
    self::assertFalse($this->ticket->access('update'));
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('entity_form', [
      'settings' => ['operation' => 'property'],
    ]);
    self::assertInstanceOf(EntityFormSource::class, $source);
    $source->setContextValue('entity', $this->ticket);
    $form = $source->getPropValue();
    self::assertSame('bb_theme:zone', $form['readonly']['properties']['#component']);
    $markup = (string) $this->container->get('renderer')->renderInIsolation($form);
    self::assertNull($this->estimateInput($markup));
    self::assertNull($this->estimateInput($markup, 'origin'));
  }

  /**
   * Freeze and unfreeze sit in the More menu; a frozen ticket names why.
   */
  public function testFrozenTicketOffersUnfreezeAndNamesTheStall(): void {
    self::assertContains('Freeze ticket', $this->headerActionLabels($this->headerActions()));
    self::assertSame('no runner', $this->inspectorRow('Stall')['value']['label'] ?? NULL, 'A classified ticket with no runner names that stall.');

    $this->ticket->setFrozen(TRUE)->save();
    $reloaded = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->load($this->ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $reloaded);
    $this->ticket = $reloaded;
    $labels = $this->headerActionLabels($this->headerActions());
    self::assertContains('Unfreeze ticket', $labels);
    self::assertNotContains('Freeze ticket', $labels);
    $stall = $this->inspectorRow('Stall')['value'];
    self::assertSame('badge', $stall['kind'] ?? NULL);
    self::assertSame('frozen', $stall['label'] ?? NULL);
    self::assertSame('wait', $stall['tone'] ?? NULL);
    self::assertNotSame('', $stall['suffix'] ?? '');
    self::assertMatchesRegularExpression(
      '/just now|.+ ago/',
      (string) ($stall['suffix'] ?? ''),
    );
  }

  /**
   * Restart runs sits in the More menu while the newest run failed.
   */
  public function testFailedTicketOffersRestartRuns(): void {
    self::assertNotContains('Restart runs', $this->headerActionLabels($this->headerActions()), 'No run, nothing to restart.');
    $newest = $this->createRun('failed', 'working', 1770000000);
    self::assertInstanceOf(BbRunInterface::class, $newest);
    $html = $this->headerActions();
    self::assertContains('Restart runs', $this->headerActionLabels($html));
    self::assertStringContainsString('/restart', $html, 'Restart runs opens the ticket\'s Restart runs dialog.');
    self::assertNotContains('Restart ticket', $this->headerActionLabels($html));
    self::assertArrayNotHasKey('cancel', $this->rowItem($newest)['cells'], 'Its run row offers no Cancel run; Restart runs is in the header.');
    $zone = $this->container->get('bb_core.run_inspector_rows')->status($newest);
    $status = (string) $this->container->get('renderer')->renderInIsolation($zone);
    self::assertStringContainsString('failed', $status);
    self::assertStringNotContainsString('Cancel run', $status, 'Its run page offers no Cancel run.');

    $state = $newest->get('state')->first();
    self::assertInstanceOf(StateItemInterface::class, $state);
    $state->applyTransitionById('cancel_failed');
    $newest->save();
    self::assertNotContains('Restart runs', $this->headerActionLabels($this->headerActions()), 'A restarted ticket has nothing left to restart.');
  }

  /**
   * Read-only blocks leave empty rows out and link related tickets as chips.
   */
  public function testReadOnlyBlocksLeaveEmptyRowsOutAndLinkTickets(): void {
    $rows_service = $this->container->get('bb_core.ticket_inspector_rows');
    self::assertSame([], $rows_service->groupBlock('effort', $rows_service->build($this->ticket)), 'Nothing to show, no block.');

    $this->enrichTheTicket();
    $rows = $rows_service->build($this->ticket);
    $relations = $rows_service->propertiesBlock($rows)['relations'];
    self::assertFalse($relations['#props']['open'], 'Relations start collapsed.');
    $chips = [];
    $items = array_merge(...array_map(static fn (array $list): array => $list['#props']['items'], $relations['#slots']['content']));
    $tickets = array_filter(
      $items,
      static fn (array $item): bool => in_array($item['cells']['label']['value'] ?? '', ['Parent', 'Blocked by'], TRUE),
    );
    foreach ($tickets as $item) {
      foreach ($item['cells'] as $key => $cell) {
        if ($key !== 'label') {
          self::assertSame('badge', $cell['kind']);
          self::assertStringContainsString('/ticket/', $cell['url']);
          $chips[] = $cell['label'];
        }
      }
    }
    self::assertNotEmpty($chips);
    self::assertTrue($rows_service->groupBlock('effort', $rows)['#props']['open'] ?? TRUE, 'Effort stays open when it has rows.');
  }

  /**
   * Spent is the ticket's unvoided time logged, the same for every reader.
   */
  public function testSpentSumsTheUnvoidedWorklogs(): void {
    $account = $this->createUser(['view bb_ticket']);
    self::assertInstanceOf(UserInterface::class, $account);
    $this->setCurrentUser($account);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog');
    $mine = (int) $account->id();
    $entries = [[5400, 0, $mine], [3600, 0, $mine], [7200, 1, $mine], [1800, 0, 1]];
    foreach ($entries as [$seconds, $voided, $owner]) {
      $entry = $storage->create([
        'owner_user_id' => $owner,
        'work_date' => '2026-12-01',
        'duration_seconds' => $seconds,
        'project_id' => $this->ticket->get('project_id')->target_id,
        'ticket_id' => $this->ticket->id(),
        'state' => 'recorded',
      ]);
      $entry->save();
      if ($voided) {
        // Voiding is a billing workflow of its own; only the flag matters here.
        $this->container->get('database')->update('bb_track_worklog')->fields(['voided' => 1])->condition('id', $entry->id())->execute();
      }
    }
    $storage->resetCache();
    $rows = $this->container->get('bb_core.ticket_inspector_rows')->build($this->ticket);
    self::assertSame('3 h', $rows['time_logged']['cells']['value']['value'], 'Voided entries are not counted; other people\'s are.');
  }

  /**
   * Documents offer the summary first, then the acceptance index; no review.
   */
  public function testDocumentsFollowTheHandoffOrder(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    foreach (['plan', 'acceptance', 'review', 'comment', 'summary'] as $type) {
      $storage->create([
        'ticket_id' => $this->ticket->id(),
        'author' => 1,
        'body' => ['value' => $type . ' body', 'format' => 'bb_rich'],
        'type' => $type,
      ])->save();
    }

    $documents = $this->container->get('bb_core.ticket_documents');
    // Acceptance criteria and the summary have places of their own.
    self::assertSame(['plan', 'review'], $documents->kinds($this->ticket->id()));
    self::assertSame('plan', $documents->active($this->ticket->id()));
  }

  /**
   * The documents field holds the newest readable comment per kind, in order.
   *
   * Other types, review included, and unpublished comments are no documents.
   */
  public function testTheDocumentsFieldHoldsTheNewestPerKind(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    $comment = function (string $type, int $created, bool $published = TRUE) use ($storage): int {
      $entity = $storage->create([
        'ticket_id' => $this->ticket->id(),
        'author' => 1,
        'body' => ['value' => $type, 'format' => 'bb_rich'],
        'type' => $type,
        'created' => $created,
      ]);
      $entity->save();
      if (!$published) {
        // A new non-review comment is always published; unpublish it after.
        self::assertInstanceOf(EntityPublishedInterface::class, $entity);
        $entity->setUnpublished()->save();
      }
      return (int) $entity->id();
    };
    $comment('plan', 1700000000);
    $newer_plan = $comment('plan', 1700000060);
    $comment('acceptance', 1700000000);
    $review = $comment('review', 1700000000);
    $comment('comment', 1700000000);
    $comment('summary', 1700000000);
    $comment('spec', 1700000000, FALSE);

    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->loadUnchanged($this->ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $shown = array_map('intval', array_column($ticket->get('documents')->getValue(), 'target_id'));
    self::assertSame([$newer_plan, $review], $shown, 'The newer plan, then the review; the unpublished spec is left out.');
  }

  /**
   * Documents show only the newest comment of the kind; no comment list.
   *
   * Older comments are kept and stay reachable on their own page.
   */
  public function testDocumentsShowOnlyTheNewestOfTheKind(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_comment');
    $ids = [];
    foreach ([1700000000, 1700000060] as $created) {
      $comment = $storage->create([
        'ticket_id' => $this->ticket->id(),
        'author' => 1,
        'body' => ['value' => 'plan of ' . $created, 'format' => 'bb_rich'],
        'type' => 'plan',
        'created' => $created,
      ]);
      $comment->save();
      $ids[] = (int) $comment->id();
    }
    [$older, $newer] = $ids;

    $shown = array_map('intval', array_column($this->ticket->get('documents')->getValue(), 'target_id'));
    self::assertSame([$newer], $shown, 'Documents hold the newer plan alone.');

    $html = $this->renderScreen();
    self::assertContains('Documents', $this->zoneHeadings($html));
    self::assertNotContains('Comments', $this->zoneHeadings($html), 'The ticket page has no Comments zone.');
    self::assertStringContainsString('plan of 1700000060', $html, 'The newer plan is on the page.');
    self::assertStringNotContainsString('plan of 1700000000', $html, 'The older plan is nowhere on the page.');

    $storage->resetCache();
    foreach ($storage->loadMultiple([$older, $newer]) as $comment) {
      self::assertInstanceOf(EntityPublishedInterface::class, $comment);
      self::assertTrue($comment->isPublished(), 'Nothing is unpublished.');
      self::assertTrue($comment->access('view'), 'Each plan stays readable on its own page.');
    }
  }

  /**
   * Sub-tickets sit in the main area; Relations keeps Parent and Blocked by.
   */
  public function testSubTicketsSitInTheMainArea(): void {
    $this->enrichTheTicket();
    $html = $this->renderScreen();
    // The label is the summary's plain text, before its chevron.
    preg_match('#Relations.*?</summary>(.*?)</details>#s', $html, $match);
    $relations = $match[1] ?? NULL;

    self::assertIsString($relations, 'The Relations block renders.');
    self::assertStringContainsString('Blocked by', $relations);
    self::assertStringNotContainsString('Sub-tickets', $relations);
    self::assertStringNotContainsString('Show in list', $relations);
    self::assertStringContainsString('Sub-tickets', $html);
    self::assertStringContainsString('0 of 1 done', $html);
    self::assertStringNotContainsString('Show in list', $html, 'The table is the zone: no Show in list.');
    preg_match('#0 of 1 done(.*?</table>)#s', $html, $zone);
    // Not the default theme here: no table component, but the list's cells.
    self::assertStringContainsString('<table', $zone[1] ?? '', 'The sub-tickets are a table.');
    self::assertStringContainsString('data-component-id="bb_theme:state-chip"', $zone[1] ?? '', 'Each row names its state.');
    self::assertStringContainsString('Child', $zone[1] ?? '');
  }

  /**
   * The canvas has no header: the shell's page header carries the ticket.
   *
   * The shell's breadcrumb and actions take the ticket from the route; the
   * inspector has no footer, and Addons is a More menu item, not a card.
   */
  public function testTheShellPageHeaderCarriesTheTicket(): void {
    foreach (['/recipes/bakers/config/', '/config/sync/'] as $directory) {
      $display = Yaml::decode((string) file_get_contents(
        dirname(DRUPAL_ROOT) . $directory . 'core.entity_view_display.bb_ticket.bb_ticket.full.yml',
      ));
      $canvas = $display['third_party_settings']['display_builder']['sources'][0]['source']['component'];
      self::assertArrayNotHasKey('header', $canvas['slots'], $directory);
      self::assertSame(['component'], array_column($canvas['slots']['inspector']['sources'], 'source_id'), $directory);
      self::assertArrayNotHasKey('footer', $canvas['slots']['inspector']['sources'][0]['source']['component']['slots'], $directory);

      $shell = Yaml::decode((string) file_get_contents(dirname(DRUPAL_ROOT) . $directory . 'island.profile.bb_shell.yml'));
      $yaml = Yaml::encode($shell);
      self::assertStringContainsString('source_id: bb_ticket_breadcrumb', $yaml, $directory);
      self::assertStringContainsString('source_id: bb_ticket_interventions', $yaml, $directory);
    }
  }

  /**
   * A ticket with NO description renders, and renders NO Description zone.
   *
   * THE CLASS OF GAP THIS EXISTS FOR: nothing asserted the empty case, so the
   * Description zone shipped with a defect that only a real record could
   * show. The zone feeds the REQUIRED prop `rich-text.body` from
   * `field_property:bb_ticket:description:processed`, and ui_patterns
   * DELIBERATELY strips empty prop values before SDC sees them
   * (`ComponentElementBuilder::isPropValueEmpty()` — "empty value is not the
   * same as missing value"), so a required prop bound to a Drupal field is
   * unsatisfiable the moment the field is empty. SDC then threw from inside
   * Twig and the WHOLE SCREEN answered 500 — measured on
   * `/bakers/ticket/GL-E2E-DROPSH`, 500, against `/bakers/ticket/BB-142`, 200.
   *
   * Asserted on the RENDERED markup rather than on a prop, for the reason the
   * inspector's own render test gives twice over: the bug was invisible in the
   * build array, where the prop simply was not there.
   *
   * The zone is ABSENT, not empty. A heading over nothing is a promise the
   * screen does not keep, so `zone` renders no `<section>` at all when it has
   * neither content nor actions.
   */
  public function testTicketWithoutDescriptionRendersWithoutTheAboutZone(): void {
    $before = $this->renderScreen();
    self::assertSame(
      ['Description', 'Runs', 'Properties'],
      $this->zoneHeadings($before),
      'The control: Description and Runs saying it has no runs yet, then the property block.',
    );

    $this->ticket->set('description', NULL);
    $this->ticket->save();
    $this->container->get('cache.render')->deleteAll();

    $html = $this->renderScreen();
    self::assertNotSame('', $html, 'The screen renders at all — this is the 500.');
    self::assertStringContainsString(
      'canvas',
      $html,
      'The screen is the whole screen, not a fragment that survived.',
    );
    self::assertSame(
      ['Runs', 'Properties'],
      $this->zoneHeadings($html),
      'No description, no Description zone; the others keep their headings.',
    );
    self::assertStringNotContainsString(
      'class="rich-text',
      $html,
      'An empty body renders NOTHING, not an empty prose box.',
    );
  }

  /**
   * A reader who may see no run gets NO Runs zone (BB-414).
   *
   * `bb_run` declares `administer bakers` as its `admin_permission`, and the
   * trail queries runs with access checks; a reader without it would otherwise
   * get a Runs heading over nothing. Hiding the zone removes that misleading
   * sight; the permission model itself is deliberately unchanged here.
   */
  public function testTheRunsZoneIsAbsentWhenNoRunIsVisible(): void {
    $this->giveTheTicketItsRuns();
    $privileged = $this->renderScreen();
    self::assertContains('Runs', $this->zoneHeadings($privileged), 'The control: a reader who MAY see the runs gets the zone.');
    self::assertCount(3, $this->trailSteps($privileged));

    // The same ticket, the same runs, a reader without `administer bakers`.
    $reader = $this->createUser(['view bb_ticket']);
    self::assertInstanceOf(UserInterface::class, $reader);
    $this->setCurrentUser($reader);
    $this->container->get('cache.render')->deleteAll();

    $html = $this->renderScreen();
    self::assertNotSame('', $html, 'The screen still renders for this reader.');
    self::assertCount(0, $this->trailSteps($html), 'No run is visible to this reader.');
    self::assertNotContains('Runs', $this->zoneHeadings($html), 'And no heading is left standing over the zone they cannot see into.');
  }

  /**
   * A run administrator is told "No runs yet" in the Runs zone's body.
   *
   * Only a reader who may view every run is told there are none: for anyone
   * else a count of 0 visible runs is not that statement.
   */
  public function testRunAdministratorSeesNoRunsYet(): void {
    $administrator = $this->createUser(['administer bakers']);
    self::assertInstanceOf(UserInterface::class, $administrator);
    $this->setCurrentUser($administrator);

    $html = $this->renderScreen();
    self::assertContains('Runs', $this->zoneHeadings($html));
    self::assertStringContainsString('No runs yet', $html, 'The Runs zone says it has none.');
    self::assertCount(0, (new Crawler($html))->filter('[data-badge-label]')->reduce(static fn (Crawler $badge): bool => trim($badge->text()) === 'No runs yet'), 'Not as a badge on the heading row.');
  }

  /**
   * The Runs heading row repeats no run summary: the header line names it.
   */
  public function testRunsHeadingRepeatsNoRunSummary(): void {
    $this->giveTheTicketItsRuns();
    $this->container->get('cache.render')->deleteAll();
    $row = (new Crawler($this->renderScreen()))->filterXPath('//h2[@data-zone-heading][normalize-space(.)="Runs"]/../following-sibling::div[1]');
    self::assertCount(0, $row->filter('[data-badge-label]'));
  }

  /**
   * The trail counts the earlier runs and links the two newest, oldest first.
   */
  public function testTheRunsTrailLinksTheTwoNewest(): void {
    $this->giveTheTicketItsRuns();
    $steps = $this->trailSteps($this->renderScreen());

    self::assertCount(3, $steps);
    self::assertStringStartsWith('+1 earlier', $steps->eq(0)->text());
    self::assertCount(0, $steps->eq(0)->filter('a'), 'The earlier runs are counted, not linked.');
    self::assertStringContainsString('18s', $steps->eq(0)->text(), 'The earlier runs say what they took.');
    self::assertSame('Plan · done', $steps->eq(1)->filter('a')->text());
    self::assertSame('Working · running', $steps->eq(2)->filter('a')->text());
    self::assertStringContainsString('on srv01-bakers', $steps->eq(2)->text(), 'A running run names its runner.');
    foreach ([1, 2] as $index) {
      self::assertMatchesRegularExpression('#/run/#', (string) $steps->eq($index)->filter('a')->attr('href'));
    }
  }

  /**
   * Cancel run sits on the active run's own row and names that run.
   */
  public function testCancelRunSitsOnTheActiveRunsRow(): void {
    $running = $this->createRun('running', 'working', 1770090000);
    $done = $this->createRun('done', 'plan', 1770003600);

    $row = $this->runRow($running);
    $html = (string) $this->container->get('renderer')->renderInIsolation($row);
    self::assertMatchesRegularExpression(
      '#data-cell="cancel">.*?run=' . preg_quote($running->uuid(), '#') . '.*?>\s*Cancel run\s*<#s',
      $html,
      'The running run offers Cancel run for itself.',
    );
    $row = $this->runRow($done);
    $html = (string) $this->container->get('renderer')->renderInIsolation($row);
    self::assertStringNotContainsString('data-cell="cancel"', $html, 'A finished run offers none.');
    self::assertSame($running->toUrl()->toString(), $this->rowItem($running)['url'] ?? NULL, 'The row still opens the run.');
  }

  /**
   * The newest failed run is danger, says why and offers its actions.
   *
   * Both runs record an error-log size without a stored file, so neither has
   * a log to offer or to point to.
   */
  public function testFailedRunRowShowsReasonAndActions(): void {
    $this->assignTheConductors();
    $older = $this->createRun('failed', 'working', 1770000000);
    $newest = $this->createRun('failed', 'working', 1770003600);
    foreach ([$older, $newest] as $run) {
      self::assertInstanceOf(BbRunInterface::class, $run);
      $run->set('error_log_bytes', 42)->save();
    }

    $item = $this->rowItem($newest);
    self::assertSame('critical', $item['accent']);
    self::assertSame('critical', $item['cells']['state']['tone']);
    self::assertSame('No reason and no log were recorded.', $item['detail']);
    self::assertSame(['Retry', 'Re-dispatch'], $this->actionLabels($item), 'No Log for a file that is not there.');
    self::assertStringContainsString('run_action=retry', $item['cells']['retry']['href']);
    self::assertStringContainsString('run_action=redispatch', $item['cells']['redispatch']['hx']['get']);

    $item = $this->rowItem($older);
    self::assertSame('critical', $item['accent']);
    self::assertSame('No reason and no log were recorded.', $item['detail']);
    self::assertSame([], $this->actionLabels($item), 'An older failed run without a log offers nothing.');

    $guest = $this->createUser(['view bb_ticket']);
    self::assertInstanceOf(UserInterface::class, $guest);
    $this->setCurrentUser($guest);
    $item = $this->rowItem($newest);
    self::assertSame('No reason and no log were recorded.', $item['detail']);
    self::assertSame([], $this->actionLabels($item), 'A guest sees the reason, no intervention and no log.');
  }

  /**
   * A failed run that cannot be retried names the ticket's stall instead.
   */
  public function testFrozenTicketsFailedRunNamesTheStall(): void {
    $this->assignTheConductors();
    $failed = $this->createRun('failed', 'working', 1770000000);
    $this->ticket->setFrozen(TRUE)->save();

    $item = $this->rowItem($failed);
    self::assertSame([], $this->actionLabels($item));
    self::assertSame('frozen', $item['cells']['stall']['label'] ?? NULL);
  }

  /**
   * A claimed run explains its claim and an expired run its lapse.
   */
  public function testClaimedRunRowExplainsTheClaim(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $claimed = $this->createRun('claimed', 'working', $now - 120);
    self::assertInstanceOf(BbRunInterface::class, $claimed);
    $claimed->set('created', $now - 120)->set('claim_expires_at', $now + 600)->save();
    // A label that HTML-escapes: the sentence must reach the page escaped once.
    $conductor = $claimed->get('conductor_id')->entity;
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    $conductor->set('label', "O'Brien & Co")->save();

    $item = $this->rowItem($claimed);
    self::assertSame('attention', $item['accent']);
    self::assertSame('attention', $item['cells']['state']['tone']);
    self::assertStringStartsWith("Claimed by O'Brien & Co ", $item['detail']);
    self::assertMatchesRegularExpression('/, not started yet\. The claim lapses in \d+ minutes; after that the run expires and the ticket can be claimed again\.$/', $item['detail']);
    self::assertSame(['Cancel run'], $this->actionLabels($item));

    $row = $this->runRow($claimed);
    $html = (string) $this->container->get('renderer')->renderInIsolation($row);
    self::assertStringContainsString('Claimed by O&#039;Brien &amp; Co ', $html);
    self::assertStringNotContainsString('&amp;#039;', $html);
    self::assertStringNotContainsString('&amp;amp;', $html);

    $expired = $this->createRun('expired', 'working', $now - 3600);
    self::assertSame(
      'The claim lapsed before the run started. The ticket can be claimed again.',
      $this->rowItem($expired)['detail'],
    );
  }

  /**
   * EVERY STATE CARRIES ITS OWN GLYPH — six states, six distinct sprites.
   *
   * This is C2 rather than decoration, and the entity mapping says why: tone is
   * COLOUR, so a state told only by its tone is a state a colour-blind reader
   * cannot read. The mapping this row's shape came from replaced one that
   * collided `running` and `done` on the same tone. Asserted as a SET so a
   * duplicate glyph fails even when all five render.
   */
  public function testEveryRunStateCarriesItsOwnGlyph(): void {
    $glyphs = [];
    foreach (['claimed', 'running', 'done', 'expired', 'failed', 'cancelled'] as $state) {
      $run = $this->createRun($state, 'working', 1770000000);
      $row = $this->runRow($run);
      $html = (string) $this->container->get('renderer')->renderInIsolation($row);
      preg_match('#sprite\.svg(?:\?[^"\#]*)?\#([a-z-]+)#', $html, $match);
      $glyphs[$state] = $match[1] ?? '';
      $run->delete();
    }

    self::assertSame(
      [
        'claimed' => 'lock',
        'running' => 'run',
        'done' => 'check',
        'expired' => 'clock',
        'failed' => 'alert-triangle',
        'cancelled' => 'x-circle',
      ],
      $glyphs,
      'The glyph map is the entity mapping\'s, and no two states share one.',
    );

    // A glyph naming a symbol that does not exist renders NOTHING — the
    // `<use href="…sprite.svg#name">` resolves to no element and the badge is
    // told by tone alone, which is the exact colour-blind failure this test
    // exists to prevent (BB-536 review-4). Checking against the theme's own
    // icon sources is what a hardcoded expectation above cannot catch: it
    // would happily assert a name that has never existed.
    $icon_dir = \Drupal::service('extension.list.theme')->getPath('bb_theme') . '/assets/icons/src';
    foreach ($glyphs as $state => $glyph) {
      self::assertFileExists("$icon_dir/$glyph.svg", "State '$state' names a glyph with no icon source.");
    }
  }

  /**
   * The TRIPWIRE under the whole binding: `items` still guesses `unknown`.
   *
   * `BbRunRowSource` declares `prop_types: ['unknown']`, and that is the only
   * reason display_builder resolves it for this prop — ui_patterns'
   * compatibility checker does not descend into an array item's object
   * `properties`, so `list.items` comes out `unknown` and NO contrib source
   * declares that. If a future release starts guessing a real PropType,
   * `SourcePluginBase::getValue()` would hunt a conversion path from `unknown`,
   * find none, and the zone would go empty again WITHOUT AN ERROR — which is
   * exactly how the gap survived every gate the first time. Asserted here so
   * that release is a red test instead.
   */
  public function testTheItemsPropStillGuessesTheUnknownPropType(): void {
    // The component lives in the theme, so the theme has to be installed
    // before the component manager can see it at all.
    $this->container->get('theme_installer')->install(['bb_theme']);
    $schema = $this->container->get('plugin.manager.sdc')
      ->find('bb_theme:list')->metadata->schema['properties'] ?? [];
    $guess = $this->container->get('plugin.manager.ui_patterns_prop_type')
      ->guessFromSchema($schema['items']);

    self::assertSame('unknown', $guess?->getPluginId());
    self::assertContains(
      'unknown',
      $this->container->get('plugin.manager.ui_patterns_source')
        ->getDefinition('bb_run_row')['prop_types'],
      'The source declares the PropType the prop actually guesses.',
    );
  }

  /**
   * Builds the full entity display the way the canonical route does.
   *
   * @return array<mixed>
   *   The resolved entity-view render array.
   */
  private function screen(): array {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $builder = $this->container->get('entity_type.manager')->getViewBuilder('bb_ticket');
    $build = $builder->view($this->ticket, 'full');
    $this->container->get('renderer')->renderInIsolation($build);
    return $build;
  }

  /**
   * Renders the screen to markup.
   */
  private function renderScreen(): string {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $builder = $this->container->get('entity_type.manager')->getViewBuilder('bb_ticket');
    $build = $builder->view($this->ticket, 'full');
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * The inspector's `list` items — the sixteen rows, as DATA.
   *
   * `list.items` is a PROP and not a slot (F10), which is exactly why the rail
   * cannot come from a view mode: props carry scalar data only, and no
   * display_builder source produces a nested array of keyed cells.
   *
   * @return array<int, array<string, mixed>>
   *   The item array.
   */
  private function inspectorItems(): array {
    return array_values($this->container->get('bb_core.ticket_inspector_rows')->build($this->ticket));
  }

  /**
   * The Properties block's visible rows, empty stall omitted.
   *
   * @return array<int, array<string, mixed>>
   *   The item array.
   */
  private function propertiesItems(): array {
    $rows = $this->container->get('bb_core.ticket_inspector_rows');
    return self::blockItems($rows->propertiesBlock($rows->build($this->ticket)));
  }

  /**
   * The rows of the property block, in order.
   *
   * @param array<string, mixed> $blocks
   *   The blocks as `TicketInspectorRows::propertiesBlock()` returns them.
   *
   * @return array<int, array<string, mixed>>
   *   The `list` items.
   */
  private static function blockItems(array $blocks): array {
    $items = [];
    $relations = $blocks['relations']['#slots']['content']['#slots']['content'] ?? [];
    foreach (array_merge($blocks['properties']['#slots']['content'] ?? [], $relations) as $list) {
      array_push($items, ...($list['#props']['items'] ?? []));
    }
    return $items;
  }

  /**
   * One inspector row's cells, addressed by its visible label.
   *
   * @param string $label
   *   The row's label, e.g. `Env vars`.
   *
   * @return array<string, array<string, mixed>>
   *   The row's cells.
   */
  private function inspectorRow(string $label): array {
    foreach ($this->inspectorItems() as $item) {
      if ((string) $item['cells']['label']['value'] === $label) {
        return $item['cells'];
      }
    }
    self::fail(sprintf('The inspector has no "%s" row.', $label));
  }

  /**
   * Fills every meta field the rail reads, so the rows have values to show.
   *
   * Deliberately ONE fixture rather than one per row: the rail's claim is that
   * all fourteen fields have a place, and fourteen separate fixtures would let
   * a field be dropped between them without any test noticing.
   */
  private function enrichTheTicket(): void {
    $etm = $this->container->get('entity_type.manager');
    $project_id = $this->ticket->get('project_id')->target_id;

    foreach (['Christian Wiedemann', 'Sven Gruber', 'Marieke van Dijk'] as $name) {
      $account = $etm->getStorage('user')->create(['name' => $name]);
      $account->save();
      $accounts[$name] = $account;
    }

    $owner = $etm->getStorage('user')->create(['name' => 'conductor-owner']);
    $owner->save();
    $conductor = $etm->getStorage('bb_conductor')->create([
      'conductor_id' => 'cw-framework',
      'label' => 'cw-framework',
      'owner_user_id' => $owner->id(),
      'status' => 'online',
      'project_id' => $project_id,
      'last_seen' => $this->container->get('datetime.time')->getRequestTime(),
    ]);
    $conductor->save();

    $labels = [];
    foreach (['backend', 'ui'] as $name) {
      $term = $etm->getStorage('bb_term')->create([
        'vid' => 'label',
        'name' => $name,
        'workspace_id' => $this->workspace->id(),
      ]);
      $term->save();
      $labels[] = $term->id();
    }

    $environment = $etm->getStorage('bb_environment')->create([
      'name' => 'develop',
      'project_id' => $project_id,
    ]);
    $environment->save();

    $related = [];
    foreach (['child', 'blocker', 'referenced', 'parent'] as $role) {
      $other = $etm->getStorage('bb_ticket')->create([
        'workflow' => 'bb_work',
        'title' => ucfirst($role),
        'state' => 'working',
        'project_id' => $project_id,
      ]);
      $other->save();
      self::assertInstanceOf(BbTicketInterface::class, $other);
      $related[$role] = $other;
    }
    $related['child']->set('parent_id', $this->ticket->id())->save();

    $this->ticket
      ->set('assignee_user_id', $accounts['Marieke van Dijk']->id())
      ->set('conductor_id', $conductor->id())
      ->set('priority', 2)
      ->set('labels', $labels)
      ->set('time_estimate', 4 * 3600)
      ->set('time_spent', 3 * 3600)
      ->set('branch_name', 'feat/bb-142-detail')
      ->set('environments', [$environment->id()])
      ->set('env_vars', "BB_TARGET=super-secret-value\n")
      ->set('parent_id', $related['parent']->id())
      ->set('blocked_by', [$related['blocker']->id()])
      ->set('referenced_tickets', [$related['referenced']->id()]);
    $this->ticket->save();

    // Reloaded so the computed reverse references — `sub_tickets`,
    // `base_branch`, `effective_env_vars` — are recomputed against the saved
    // relations rather than answering from the pre-save item lists.
    $storage = $etm->getStorage('bb_ticket');
    $storage->resetCache([$this->ticket->id()]);
    $reloaded = $storage->load($this->ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $reloaded);
    $this->ticket = $reloaded;
  }

  /**
   * The state-flow component inside the band's flow slot.
   *
   * A stall badge may share the slot, in which case the chain sits at `state`.
   *
   * @param array<string, mixed> $band
   *   The summary-band render array.
   *
   * @return array<string, mixed>
   *   The `bb_theme:state-flow` render array.
   */
  private function stateFlowOf(array $band): array {
    $flow = $band['#slots']['flow'] ?? [];
    if (($flow['#component'] ?? NULL) === 'bb_theme:state-flow') {
      return $flow;
    }
    return $flow['state'] ?? [];
  }

  /**
   * The band's `flow` part from the header source.
   *
   * @return array<mixed>
   *   The part's render array.
   */
  private function bandPart(string $part): array {
    $source = $this->container->get('plugin.manager.ui_patterns_source')
      ->createInstance('bb_ticket_detail_header', SourcePluginBase::buildConfiguration('content', [], ['source' => ['part' => $part]], []));
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $source->setContextValue('entity', $this->ticket);
    $value = $source->getPropValue();
    self::assertIsArray($value);
    return $value;
  }

  /**
   * Gives the ticket one link of every kind, saved through the normaliser.
   *
   * Saved rather than set, because `BbTicket::preSave()` is what writes
   * `options.bakers.kind` — a fixture that set the options by hand would test
   * the mapper against data the application never produces.
   */
  private function giveTheTicketItsLinks(): void {
    $this->ticket->set('links', [
      ['uri' => 'https://gitlab.example.com/g/g/-/merge_requests/88', 'title' => 'MR !88'],
      ['uri' => 'https://gitlab.example.com/g/g/-/tree/feat/x', 'title' => 'Branch'],
      ['uri' => 'https://gitlab.example.com/g/g/-/pipelines/48213', 'title' => 'Pipeline'],
      ['uri' => 'https://gitlab.example.com/g/g/-/jobs/1/artifacts/file/r.html', 'title' => 'Report'],
      ['uri' => 'https://bb-142.ddev.site/admin/bakers/tickets', 'title' => 'Worktree'],
      ['uri' => 'https://example.com/designbook/index.html', 'title' => 'Designbook'],
      ['uri' => 'https://example.com/readme', 'title' => 'Docs'],
    ]);
    $this->ticket->save();
  }

  /**
   * Writes the six shipped ticket-detail config objects into active config.
   *
   * READ FROM THE SHIPPED FILES, RAW, and both halves are deliberate. Raw,
   * because `EntityDisplayBase::preSave()` materialises `content` and `hidden`
   * on the first save — creating these through the entity API would test the
   * re-saved form rather than the bytes that ship, which is precisely the
   * difference `designbook/sync/README.md` warns costs a `ddev init`. From the
   * install-path copies rather than `config/sync`, because those are the copies
   * the recipe installs and they are the ones without a `uuid`.
   *
   * THE SIX DO NOT ALL COME FROM ONE DIRECTORY, and that is the shipping split
   * rather than an accident of this fixture (BB-414, revising D4). The three
   * VIEW MODES stay in `bb_core/config/optional`: they carry no
   * `third_party_settings.display_builder`, so nothing about them is unsafe on
   * the plain module-install path that every Kernel and Functional test takes,
   * and being created at module-install time is exactly what guarantees a mode
   * exists before the display naming it is imported. The three DISPLAYS moved
   * to `recipes/bakers/config/`, because `RecipeRunner::installModule()` runs
   * `ConfigInstaller::installOptionalConfig()` — anything under
   * `config/optional` is created at MODULE-INSTALL time, before the recipe's
   * `config:` step creates the `label` vocabulary that ui_patterns'
   * sample `bb_ticket` needs, and the resulting `Missing entity bundle`
   * aborts the whole recipe. The same move is what stopped a display_builder
   * third-party-settings payload reaching `bb_login`'s functional tests,
   * which have no schema for it.
   *
   * `installConfig(['bb_core'])` cannot do any of this: it reads
   * `config/install` only.
   */
  private function installTicketDetailDisplays(): void {
    $module = $this->container->get('extension.list.module')->getPath('bb_core');
    $recipe = dirname(DRUPAL_ROOT) . '/recipes/bakers/config';
    $target = $this->container->get('config.storage');
    // `filter.format.bb_rich` FIRST, and it is not optional decoration: the
    // Description zone feeds `rich-text.body` from `description:processed`, and
    // an unknown format processes to the empty string — which is now the ABSENT
    // zone rather than a 500, but a Description zone that silently disappears
    // would make every assertion below measure the wrong screen. It is written
    // one by one rather than through `installConfig(['bb_core'])`, because that
    // also installs `bb_core.settings` and ten `og.og_role.*` and dies on the
    // `label` vocabulary this test has no reason to create.
    $this->writeShippedConfig($target, $module . '/config/install', 'filter.format.bb_rich');
    foreach ([
      'core.entity_view_mode.bb_ticket.full' => $module . '/config/optional',
      'core.entity_form_mode.bb_ticket.property' => $recipe,
      'core.entity_form_display.bb_ticket.bb_ticket.property' => $recipe,
      'core.entity_view_display.bb_ticket.bb_ticket.full' => $recipe,
      'core.entity_view_mode.bb_run.teaser' => $module . '/config/optional',
      'core.entity_view_display.bb_run.bb_run.teaser' => $recipe,
      'core.entity_view_mode.bb_comment.full' => $module . '/config/optional',
      'core.entity_view_display.bb_comment.bb_comment.full' => $recipe,
      'core.entity_view_display.bb_comment.review.full' => $recipe,
      'core.entity_view_mode.bb_comment.teaser' => $module . '/config/optional',
      'core.entity_view_display.bb_comment.bb_comment.teaser' => $recipe,
      'core.entity_view_display.bb_comment.review.teaser' => $recipe,
      // Runs and documents are these views.
      'views.view.ticket_runs' => $recipe,
      'views.view.ticket_comments' => $recipe,
      'views.view.ticket_testing' => $recipe,
      // Sub-tickets and deployments are the ticket_relations view.
      'core.entity_view_mode.bb_ticket.list_item_compact' => $module . '/config/optional',
      'core.entity_view_display.bb_ticket.bb_ticket.list_item_compact' => $recipe,
      'core.entity_view_mode.bb_ticket.chip' => $recipe,
      'core.entity_view_display.bb_ticket.bb_ticket.chip' => $recipe,
      'views.view.ticket_relations' => $recipe,
    ] as $name => $directory) {
      $this->writeShippedConfig($target, $directory, $name);
    }
  }

  /**
   * Writes one SHIPPED config file into active config, byte for byte.
   *
   * @param \Drupal\Core\Config\StorageInterface $target
   *   Active config storage.
   * @param string $directory
   *   The directory the file ships in — the module's `config/optional` for the
   *   view modes, `recipes/bakers/config` for the three displays.
   * @param string $name
   *   The config name, without the `.yml`.
   */
  private function writeShippedConfig($target, string $directory, string $name): void {
    $file = $directory . '/' . $name . '.yml';
    self::assertFileExists($file, sprintf('%s ships on the recipe path.', $name));
    $data = Yaml::decode((string) file_get_contents($file));
    // A config entity needs a uuid to load, and the module-shipped copies
    // carry none — only the `config/sync` half does. Generating one here is
    // what `ConfigInstaller` does on the real install path.
    $data['uuid'] = $this->container->get('uuid')->generate();
    $target->write($name, $data);
  }

  /**
   * Three runs on the ticket — newest first, one of them timed.
   *
   * ONE FIXTURE FOR ALL THREE ROWS rather than one per assertion: the row's
   * claim is that a run's five values all reach the markup, and three separate
   * fixtures would let one drop out between them unnoticed. The third run
   * carries a `duration_s` and the other two do not, which is what makes the
   * conditional `took` pair measurable in the same render.
   */
  private function giveTheTicketItsRuns(): void {
    $this->createRun('expired', 'qualification', 1770000000, 18);
    $this->createRun('done', 'plan', 1770003600);
    $this->createRun('running', 'working', 1770090000);

    // RELOADED, because `runs` is a COMPUTED reverse reference: the item list
    // on the in-memory ticket was materialised before any run existed and does
    // not re-query. Without this the screen renders an empty Runs zone
    // and every assertion below fails for a reason that has nothing to do with
    // the display.
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $storage->resetCache([$this->ticket->id()]);
    $reloaded = $storage->load($this->ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $reloaded);
    $this->ticket = $reloaded;
  }

  /**
   * One run on the ticket, claimed by the one conductor.
   *
   * @return \Drupal\Core\Entity\EntityInterface
   *   The saved run.
   */
  private function createRun(string $state, string $from, int $started, ?int $duration = NULL) {
    $etm = $this->container->get('entity_type.manager');
    $conductor = $etm->getStorage('bb_conductor')
      ->loadByProperties(['conductor_id' => 'srv01-bakers']);
    if ($conductor === []) {
      $owner = $etm->getStorage('user')->create(['name' => 'run-owner']);
      $owner->save();
      $entity = $etm->getStorage('bb_conductor')->create([
        'conductor_id' => 'srv01-bakers',
        'label' => 'srv01-bakers',
        'owner_user_id' => $owner->id(),
        'status' => 'online',
        'project_id' => $this->ticket->get('project_id')->target_id,
        'last_seen' => $this->container->get('datetime.time')->getRequestTime(),
      ]);
      $entity->save();
    }
    else {
      $entity = reset($conductor);
    }

    $run = $etm->getStorage('bb_run')->create([
      'ticket_id' => $this->ticket->id(),
      'conductor_id' => $entity->id(),
      'state' => $state,
      'state_at_start' => $from,
      'started_at' => $started,
      'duration_s' => $duration,
    ]);
    $run->save();
    return $run;
  }

  /**
   * One run rendered in the `teaser` mode — the row on its own.
   *
   * @param \Drupal\Core\Entity\EntityInterface $run
   *   The run to render.
   *
   * @return array<mixed>
   *   The render array.
   */
  private function runRow(EntityInterface $run): array {
    $this->container->get('theme_installer')->install(['bb_theme']);
    return $this->container->get('entity_type.manager')
      ->getViewBuilder('bb_run')->view($run, 'teaser');
  }

  /**
   * The one `list` item the run row source builds for a run.
   *
   * @return array<string, mixed>
   *   The item: accent, cells and detail.
   */
  private function rowItem(EntityInterface $run): array {
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')
      ->getDefinition('unknown')['schema'] ?? ['type' => 'array'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')
      ->createInstance('bb_run_row', SourcePluginBase::buildConfiguration('items', $definition, ['source' => []], []));
    self::assertInstanceOf(BbRunRowSource::class, $source);
    $source->setContextValue('entity', $run);
    $items = $source->getPropValue();
    self::assertIsArray($items);
    self::assertCount(1, $items);
    return $items[0];
  }

  /**
   * The labels of a row item's action cells, in order.
   *
   * @param array<string, mixed> $item
   *   A run row item.
   *
   * @return array<int, string>
   *   The action labels.
   */
  private function actionLabels(array $item): array {
    $actions = array_filter($item['cells'], static fn (array $cell): bool => ($cell['kind'] ?? '') === 'action');
    return array_values(array_map(static fn (array $cell): string => (string) $cell['label'], $actions));
  }

  /**
   * Gives the ticket its conductor and a second one it may move to.
   *
   * Both belong to one owner who may take the work, so the second is a
   * re-dispatch target. `createRun()` reuses the first by its conductor id.
   */
  private function assignTheConductors(): void {
    $owner = $this->createUser(['administer bakers'], 'run-owner');
    self::assertInstanceOf(UserInterface::class, $owner);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_conductor');
    $ids = [];
    foreach (['srv01-bakers', 'srv02-bakers'] as $name) {
      $conductor = $storage->create([
        'conductor_id' => $name,
        'label' => $name,
        'owner_user_id' => $owner->id(),
        'status' => 'online',
        'project_id' => $this->ticket->get('project_id')->target_id,
        // The reader re-dispatches to it; the setting has its own tests.
        'assignment' => 'allow',
        'last_seen' => $this->container->get('datetime.time')->getRequestTime(),
      ]);
      $conductor->save();
      $ids[] = $conductor->id();
    }
    $this->ticket->set('conductor_id', $ids[0])->save();
  }

  /**
   * The steps of the Runs trail.
   */
  private function trailSteps(string $html): Crawler {
    return (new Crawler($html))->filter('ol[aria-label="Newest runs"] > li');
  }

  /**
   * The zone headings of a render, in document order.
   *
   * @return array<int, string>
   *   The headings.
   */
  private function zoneHeadings(string $html): array {
    return (new Crawler($html))->filter('[data-zone-heading]')->each(static fn (Crawler $heading): string => trim($heading->text()));
  }

  /**
   * The page header's actions on the ticket route, rendered.
   */
  private function headerActions(): string {
    $this->tabsOn(self::ROUTE, ['bb_ticket' => $this->ticket]);
    $this->container->get('theme_installer')->install(['bb_theme']);
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('bb_ticket_interventions', []);
    self::assertInstanceOf(SourcePluginBase::class, $source);
    $build = $source->getPropValue();
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * The labels of the Edit button and the More menu's items, in order.
   *
   * @return array<int, string>
   *   The labels.
   */
  private function headerActionLabels(string $html): array {
    return (new Crawler($html))->filter('.button__label, [role="menuitem"]')->each(static fn (Crawler $node): string => trim($node->text()));
  }

  /**
   * The one canvas's slots.
   *
   * @return array<string, mixed>
   *   The canvas `#slots` array.
   */
  private function canvasSlots(): array {
    $canvases = $this->findComponents($this->screen(), 'bb_theme:canvas');
    self::assertCount(1, $canvases, 'There is exactly one canvas to read slots from.');
    return $canvases[0]['#slots'] ?? [];
  }

  /**
   * Every occurrence of one SDC component id in a render array.
   *
   * @param array<mixed> $build
   *   The render array to search.
   * @param string $component
   *   The component id, e.g. `bb_theme:canvas`.
   *
   * @return array<array<mixed>>
   *   The matching component render arrays, in document order.
   */
  private function findComponents(array $build, string $component): array {
    $found = [];
    $walk = static function (array $node) use (&$walk, &$found, $component): void {
      if (($node['#component'] ?? NULL) === $component) {
        $found[] = $node;
      }
      foreach ($node as $key => $child) {
        // Render metadata can retain a component's slot values under
        // `#context`; it is not another rendered component occurrence.
        if (is_string($key) && str_starts_with($key, '#') && $key !== '#slots') {
          continue;
        }
        if (is_array($child)) {
          $walk($child);
        }
      }
    };
    $walk($build);
    return $found;
  }

  /**
   * The local tasks the tab row would draw on one route, as route names.
   *
   * @param string $route_name
   *   The route the request is on.
   * @param array<string, \Drupal\Core\Entity\EntityInterface> $parameters
   *   The upcast route parameters beyond the workspace.
   *
   * @return array<string>
   *   The tab route names, in the order the bar draws them.
   */
  private function tabsOn(string $route_name, array $parameters): array {
    $provider = $this->container->get('router.route_provider');
    $route = $provider->getRouteByName($route_name);

    $search = ['{bb_workspace}'];
    $replace = [$this->workspace->getSlug()];
    $raw = ['bb_workspace' => $this->workspace->getSlug()];
    foreach ($parameters as $name => $entity) {
      $search[] = '{' . $name . '}';
      $replace[] = (string) $entity->id();
      $raw[$name] = (string) $entity->id();
    }

    $request = Request::create(str_replace($search, $replace, $route->getPath()));
    $current = $this->container->get('request_stack')->getCurrentRequest();
    if ($current !== NULL && $current->hasSession()) {
      $request->setSession($current->getSession());
    }
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route_name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set('bb_workspace', $this->workspace);
    foreach ($parameters as $name => $entity) {
      $request->attributes->set($name, $entity);
    }
    $request->attributes->set('_raw_variables', new ParameterBag($raw));
    $this->container->get('request_stack')->push($request);

    // A fresh manager per request: LocalTaskManager caches its built tasks
    // against the route match it was asked on, so a reused instance would
    // answer for the previous route.
    $manager = $this->container->get('plugin.manager.menu.local_task');
    $manager->clearCachedDefinitions();

    $names = [];
    foreach ($manager->getLocalTasks($route_name, 0)['tabs'] as $tab) {
      $names[] = $tab['#link']['url']->getRouteName();
    }
    return $names;
  }

}
