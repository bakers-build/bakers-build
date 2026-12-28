<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Tests\bb_core\Kernel\DanglingReferenceTrait;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\bb_track\Controller\SubmissionController;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Drupal\bb_track\Form\WorklogWeekForm;
use Drupal\bb_track\Form\WorklogWeekRowForm;
use Drupal\bb_track\Form\WorklogOverviewDestination;
use Drupal\bb_track\WorklogSelection;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\OgScopeFixtureTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Yaml\Yaml;

/**
 * Personal day/week Worklog overview totals, paging and access.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class WorklogOverviewTest extends KernelTestBase {

  use DanglingReferenceTrait;

  use OgScopeFixtureTrait;
  use TeamWorldTrait;
  use UserCreationTrait;
  use BillingAccountFixtureTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file',
    'image',
    'system',
    'user',
    'field',
    'options',
    'text',
    'link',
    'filter',
    'datetime',
    'entity',
    'state_machine',
    'og',
    'views',
    'island',
    'views_filters_summary',
    'ui_patterns',
    'display_builder',
    'ui_patterns_views',
    'display_builder_views',
    'bb_core',
    'bb_track',
    'bb_track_test',
  ];

  /**
   * Account that owns fixture groups so actors are not auto-membered.
   */
  private UserInterface $worldOwner;

  /**
   * Employee A.
   */
  private UserInterface $employee;

  /**
   * Employee B.
   */
  private UserInterface $peer;

  /**
   * Site administrator who does not own A's rows.
   */
  private UserInterface $admin;

  /**
   * Workspace under test.
   */
  private BbWorkspaceInterface $workspace;

  /**
   * Permitted project P.
   */
  private BbProjectInterface $projectP;

  /**
   * Permitted project Q.
   */
  private BbProjectInterface $projectQ;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user',
      'file',
      'og_membership',
      'bb_workspace',
      'bb_group',
      'bb_team',
      'bb_project',
      'bb_ticket',
      'bb_track_submission', 'bb_track_account', 'bb_track_billing_sheet', 'bb_track_worklog', 'bb_track_worklog_change',
    ] as $entity_type_id) {
      $this->installEntitySchema($entity_type_id);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'filter', 'views']);
    $this->installOgScopeFixture();
    $this->installShippedView();
    $this->installMinimalMyWorkView();

    $permissions = [
      'record own worklog',
      'view bb_project',
      'view bb_ticket',
      'view bb_group',
    ];
    $this->createUser([], 'uid1-dummy');
    $world_owner = $this->createUser([], 'world-owner');
    $employee = $this->createUser($permissions, 'employee-a', FALSE, [
      'timezone' => 'Europe/Berlin',
    ]);
    $peer = $this->createUser($permissions, 'employee-b');
    $admin = $this->createUser(['administer bakers', 'access administration pages'], 'admin-peer');
    $this->worldOwner = $world_owner;
    $this->employee = $employee;
    $this->peer = $peer;
    $this->admin = $admin;

    $storage = $this->container->get('entity_type.manager');
    $workspace = $storage->getStorage('bb_workspace')->create([
      'name' => 'Workspace A',
      'slug' => 'workspace-a',
      'owner_user_id' => $this->worldOwner->id(),
    ]);
    $workspace->save();
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $this->workspace = $workspace;

    $group_p = $this->createGroup('Customer P');
    $group_q = $this->createGroup('Customer Q');
    $this->projectP = $this->createProject('PRJP', $group_p);
    $this->projectQ = $this->createProject('PRJQ', $group_q);
    $this->addMembership($this->workspace, $this->employee, ['lead']);
    $this->addMembership($this->workspace, $this->peer, ['lead']);
    $this->container->get('router.builder')->rebuild();
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
  }

  /**
   * Tuesday/week totals ignore B and the following Monday.
   */
  public function testDayAndWeekTotalsIgnorePeerAndNextMonday(): void {
    $this->seedCanonicalWeek();
    $day = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
    ]);
    self::assertSame(['2:30', 3], [$this->total($day), count($day->result)]);

    $day_p = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
      'project' => (string) $this->projectP->id(),
    ]);
    self::assertSame('2:00', $this->total($day_p));
    self::assertCount(2, $day_p->result);

    $week = $this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-10-06',
    ]);
    self::assertSame('4:30', $this->total($week));
    // Week mode shows the aggregate grid; it lists no rows.
    self::assertCount(0, $week->result);

    $week_p = $this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-10-06',
      'project' => (string) $this->projectP->id(),
    ]);
    self::assertSame('4:00', $this->total($week_p));
    self::assertCount(0, $week_p->result);

    $monday = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-12',
    ]);
    self::assertSame('4:00', $this->total($monday));
    self::assertCount(1, $monday->result);
  }

  /**
   * Pagination does not change the unpaged total, including equal durations.
   */
  public function testPagerDoesNotChangeTotalAndEmptyWeekIsZero(): void {
    for ($i = 0; $i < 26; $i++) {
      $this->createRecorded($this->employee, [
        'work_date' => '2026-09-15',
        'duration_seconds' => 60,
        'description' => 'Minute ' . $i,
      ]);
    }
    $page1 = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-09-15',
    ], 0);
    $page2 = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-09-15',
    ], 1);
    self::assertCount(25, $page1->result);
    self::assertCount(1, $page2->result);
    self::assertSame('0:26', $this->total($page1));
    self::assertSame('0:26', $this->total($page2));

    $empty = $this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-08-03',
    ]);
    self::assertCount(0, $empty->result);
    self::assertSame('0:00', $this->total($empty));
    $markup = $this->renderView($empty);
    self::assertStringContainsString('No time entries for this period.', $markup);
  }

  /**
   * Anonymous, peer and administrator never see A's rows or totals.
   */
  public function testForeignActorsCannotReadOwnerRowsOrTotals(): void {
    $this->seedCanonicalWeek();
    $query = [
      'mode' => 'day',
      'date' => '2026-10-06',
      'owner_user_id' => (string) $this->employee->id(),
    ];
    $peer = $this->overview($this->peer, $query);
    self::assertCount(1, $peer->result);
    $peer_row = $peer->result[0]->_entity;
    self::assertInstanceOf(Worklog::class, $peer_row);
    self::assertSame((string) $this->peer->id(), (string) $peer_row->getOwnerId());
    self::assertSame('9:00', $this->total($peer));

    $admin = $this->overview($this->admin, $query);
    self::assertCount(0, $admin->result);
    self::assertSame('0:00', $this->total($admin));

    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $anonymous = $this->overview(NULL, $query);
    self::assertCount(0, $anonymous->result);
    self::assertSame('0:00', $this->total($anonymous));
  }

  /**
   * Invalid query values produce no rows rather than an unrestricted list.
   */
  public function testInvalidSelectionDoesNotBroaden(): void {
    $this->seedCanonicalWeek();
    foreach ([
      ['mode' => 'month', 'date' => '2026-10-06'],
      ['mode' => 'day', 'date' => '06-10-2026'],
      ['mode' => ['day'], 'date' => '2026-10-06'],
      ['mode' => 'day', 'date' => '2026-10-06', 'project' => '999999'],
      ['mode' => 'day', 'date' => '2026-10-06', 'project' => [(string) $this->projectP->id()]],
    ] as $query) {
      $view = $this->overview($this->employee, $query);
      self::assertCount(0, $view->result, print_r($query, TRUE));
      self::assertSame('0:00', $this->total($view), print_r($query, TRUE));
    }
  }

  /**
   * Deleted project hours leave the workspace list (no live workspace).
   */
  public function testDeletedProjectHoursLeaveTheWorkspaceOverview(): void {
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 4500,
      'description' => 'Gone project',
    ]);
    $this->removeRowsOnly($this->projectP);
    $view = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
    ]);
    self::assertCount(0, $view->result);
    self::assertSame('0:00', $this->total($view));
  }

  /**
   * Hours on another workspace's project stay off this workspace's list.
   */
  public function testOtherWorkspaceHoursAreExcluded(): void {
    $foreign_project = $this->createForeignProject();
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 3600,
      'project_id' => $foreign_project->id(),
      'description' => 'Other workspace hour',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 1800,
      'description' => 'Home workspace hour',
    ]);
    $view = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
    ]);
    self::assertCount(1, $view->result);
    self::assertSame('0:30', $this->total($view));
    $markup = $this->renderView($view);
    self::assertStringContainsString('Home workspace hour', $markup);
    self::assertStringNotContainsString('Other workspace hour', $markup);
  }

  /**
   * The shipped view has one display per calendar context and no join.
   */
  public function testShippedViewHasFourCalendarContexts(): void {
    $view = Views::getView('worklog');
    self::assertInstanceOf(ViewExecutable::class, $view);
    $displays = $view->storage->get('display');
    $expected = [
      'page' => ['_workspace/%bb_workspace/time', 'workspace'],
      'personal' => ['user/%user/time', 'personal'],
      'team' => ['_workspace/%bb_workspace/team/%bb_team/time', 'team'],
      'project' => ['_workspace/%bb_workspace/project/%bb_project/time', 'project'],
    ];
    foreach ($expected as $id => [$path, $context]) {
      self::assertSame($path, $displays[$id]['display_options']['path']);
      $filters = $displays[$id]['display_options']['filters'] ?? $displays['default']['display_options']['filters'];
      self::assertSame($context, $filters['bb_worklog_period']['context']);
    }
    self::assertSame([], $displays['default']['display_options']['arguments'] ?? []);
    self::assertSame([], $displays['default']['display_options']['relationships'] ?? []);
  }

  /**
   * A team lead's own views stay owner-only after read access widens.
   */
  public function testLeadMyTimeStaysOwnerOnly(): void {
    $w = $this->createTeamWorld();
    $own = (int) $this->teamEntry('L', 'P1')->id();
    $this->teamEntry('M', 'P1');
    $page = $this->calendar('page', $w['L'], ['bb_workspace' => $w['W1']], ['mode' => 'day', 'date' => '2026-12-08']);
    self::assertSame([$own], $this->rowIds($page));
    $personal = $this->calendar('personal', $w['L'], ['user' => $w['L']], ['mode' => 'day', 'date' => '2026-12-08']);
    self::assertSame([$own], $this->rowIds($personal));
  }

  /**
   * The personal view spans workspaces and keeps a deleted project.
   */
  public function testPersonalViewSpansWorkspacesAndKeepsDeletedProject(): void {
    $w = $this->createTeamWorld();
    $p1 = (int) $this->teamEntry('M', 'P1')->id();
    $p2 = (int) $this->teamEntry('M', 'P2')->id();
    $gone_project = $this->createProject('GONE', $this->createGroup('Gone customer', $w['W1']));
    $gone = Worklog::create([
      'owner_user_id' => $w['M']->id(),
      'work_date' => '2026-12-08',
      'timezone' => 'UTC',
      'duration_seconds' => 600,
      'description' => 'Gone project work',
      'derivation' => 'manual',
      'state' => 'recorded',
      'project_id' => $gone_project->id(),
    ]);
    LegacyWorklogFixture::save($gone);
    $this->removeRowsOnly($gone_project);

    $view = $this->calendar('personal', $w['M'], ['user' => $w['M']], ['mode' => 'day', 'date' => '2026-12-08']);
    $ids = $this->rowIds($view);
    sort($ids);
    self::assertSame([$p1, $p2, (int) $gone->id()], $ids);
    self::assertStringContainsString('Unresolved project', $this->renderDisplay($view, 'personal'));

    $other = $this->calendar('personal', $w['L'], ['user' => $w['M']], ['mode' => 'day', 'date' => '2026-12-08']);
    self::assertSame([], $this->rowIds($other));
  }

  /**
   * Forged person, project and ticket values invalidate the selection.
   */
  public function testForgedFiltersInvalidate(): void {
    $w = $this->createTeamWorld();
    $this->teamEntry('M', 'P1');
    $this->teamEntry('M2', 'P2');
    foreach ([
      ['person' => (string) $w['M2']->id()],
      ['person' => [(string) $w['M']->id()]],
      ['person' => '-1'],
      ['project' => (string) $w['P2']->id()],
      ['project' => (string) $w['P1']->id(), 'ticket' => '999'],
      ['ticket' => '1'],
    ] as $forged) {
      $query = ['mode' => 'day', 'date' => '2026-12-08'] + $forged;
      $view = $this->calendar('team', $w['L'], ['bb_workspace' => $w['W1'], 'bb_team' => $w['T1']], $query);
      self::assertSame([], $this->rowIds($view), print_r($forged, TRUE));
      $markup = $this->renderDisplay($view, 'team');
      self::assertStringContainsString('Total recorded time: 0:00', $markup, print_r($forged, TRUE));
    }
    $valid = $this->calendar('team', $w['L'], ['bb_workspace' => $w['W1'], 'bb_team' => $w['T1']], [
      'mode' => 'day',
      'date' => '2026-12-08',
      'person' => (string) $w['M']->id(),
    ]);
    self::assertCount(1, $valid->result);
  }

  /**
   * A project view narrows each viewer's authorized dataset.
   */
  public function testProjectDisplayShowsAuthorizedPeopleOnly(): void {
    $w = $this->createTeamWorld();
    $l = (int) $this->teamEntry('L', 'P1')->id();
    $m = (int) $this->teamEntry('M', 'P1')->id();
    $this->teamEntry('M', 'P2');
    $attributes = ['bb_workspace' => $w['W1'], 'bb_project' => $w['P1']];
    $query = ['mode' => 'day', 'date' => '2026-12-08'];
    $lead = $this->rowIds($this->calendar('project', $w['L'], $attributes, $query));
    sort($lead);
    self::assertSame([$l, $m], $lead);
    self::assertSame([$m], $this->rowIds($this->calendar('project', $w['M'], $attributes, $query)));
    $team = ['bb_workspace' => $w['W1'], 'bb_team' => $w['T1']];
    self::assertSame([], $this->rowIds($this->calendar('team', $w['M'], $team, $query)));
  }

  /**
   * Day totals cover every matching row, not one page, and skip peers.
   */
  public function testStripTotalsIgnorePagerAndPeers(): void {
    for ($i = 0; $i < 26; $i++) {
      $this->createRecorded($this->employee, [
        'work_date' => '2026-09-15',
        'duration_seconds' => 60,
        'description' => 'Minute ' . $i,
      ]);
    }
    $this->createRecorded($this->peer, ['work_date' => '2026-09-15', 'duration_seconds' => 3600]);
    $day = ['mode' => 'day', 'date' => '2026-09-15'];
    $selection = $this->selectionFor('workspace', $this->workspace, $this->employee, $day);
    $days = $this->container->get('bb_track.worklog_aggregates')->secondsByDay($selection);
    self::assertSame([
      '2026-09-14' => 0,
      '2026-09-15' => 1560,
      '2026-09-16' => 0,
      '2026-09-17' => 0,
      '2026-09-18' => 0,
      '2026-09-19' => 0,
      '2026-09-20' => 0,
    ], $days);
  }

  /**
   * Aggregates obey query access even without context conditions.
   */
  public function testAggregatesUseQueryAccess(): void {
    $w = $this->createTeamWorld();
    $this->teamEntry('M', 'P1', ['duration_seconds' => 600]);
    $this->teamEntry('L', 'P1', ['duration_seconds' => 1200]);
    $open = new WorklogSelection(
      TRUE,
      'project',
      'week',
      '2026-12-08',
      '2026-12-07',
      '2026-12-14',
      '2026-12-07',
      '2026-12-14',
      NULL,
      NULL,
      NULL,
      (int) $w['M']->id(),
      ['owners' => NULL, 'projects' => NULL],
      ['projects' => [], 'tickets' => [], 'people' => []],
    );
    $this->container->get('current_user')->setAccount($w['M']);
    $days = $this->container->get('bb_track.worklog_aggregates')->secondsByDay($open);
    self::assertSame(600, $days['2026-12-08']);
  }

  /**
   * A lead's team week grid has one row per person matching the strip.
   */
  public function testWeekGridByPersonForLead(): void {
    $w = $this->createTeamWorld();
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-08', 'duration_seconds' => 5400]);
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-10', 'duration_seconds' => 1800]);
    $this->teamEntry('L', 'P1', ['work_date' => '2026-12-09', 'duration_seconds' => 3600]);
    $this->teamEntry('M', 'P2', ['work_date' => '2026-12-08', 'duration_seconds' => 9999]);
    $this->teamEntry('M2', 'P2', ['work_date' => '2026-12-08', 'duration_seconds' => 9999]);
    $selection = $this->selectionFor('team', $w['T1'], $w['L'], ['mode' => 'day', 'date' => '2026-12-08']);
    $aggregates = $this->container->get('bb_track.worklog_aggregates');
    $grid = $aggregates->grid($selection, 'person');
    self::assertSame(['lead-l', 'member-m'], array_column($grid, 'label'));
    self::assertSame(['person' => (int) $w['M']->id()], $grid[1]['filter']);
    self::assertSame(5400, $grid[1]['days']['2026-12-08']);
    self::assertSame(1800, $grid[1]['days']['2026-12-10']);
    self::assertSame(7200, $grid[1]['total']);
    self::assertSame(3600, $grid[0]['total']);
    $days = $aggregates->secondsByDay($selection);
    self::assertSame(10800, array_sum($days));
    self::assertSame(array_sum(array_column($grid, 'total')), array_sum($days));
    $week = ['mode' => 'day', 'date' => '2026-12-08'];
    $projects = $aggregates->grid($this->selectionFor('workspace', $w['W1'], $w['M'], $week), 'project_ticket');
    self::assertSame(['Customer 1 · Project 1'], array_column($projects, 'label'));
    self::assertSame(['project' => (int) $w['P1']->id()], $projects[0]['filter']);
  }

  /**
   * An empty or invalid selection is seven zero days and no grid rows.
   */
  public function testEmptySelectionIsZero(): void {
    $aggregates = $this->container->get('bb_track.worklog_aggregates');
    foreach ([['mode' => 'week', 'date' => '2026-08-03'], ['mode' => 'month', 'date' => '2026-08-03']] as $query) {
      $selection = $this->selectionFor('workspace', $this->workspace, $this->employee, $query);
      $days = $aggregates->secondsByDay($selection);
      self::assertCount(7, $days);
      self::assertSame(0, array_sum($days));
      self::assertSame([], $aggregates->grid($selection, 'project_ticket'));
    }
  }

  /**
   * The personal calendar is owner-only; the team calendar is lead-only.
   */
  public function testCalendarRouteAccess(): void {
    $w = $this->createTeamWorld();
    $this->container->get('router.builder')->rebuild();
    $manager = $this->container->get('access_manager');
    $anonymous = new AnonymousUserSession();
    $personal = ['user' => $w['M']->id()];
    self::assertTrue($manager->checkNamedRoute('view.worklog.personal', $personal, $w['M']));
    self::assertFalse($manager->checkNamedRoute('view.worklog.personal', $personal, $w['L']));
    self::assertFalse($manager->checkNamedRoute('view.worklog.personal', $personal, $anonymous));
    $team = ['bb_workspace' => $w['W1']->getSlug(), 'bb_team' => $w['T1']->id()];
    self::assertTrue($manager->checkNamedRoute('view.worklog.team', $team, $w['L']));
    foreach (['M', 'WL', 'M2'] as $key) {
      self::assertFalse($manager->checkNamedRoute('view.worklog.team', $team, $w[$key]), $key);
    }
    self::assertFalse($manager->checkNamedRoute('view.worklog.team', $team, $anonymous));
    $project = ['bb_workspace' => $w['W1']->getSlug(), 'bb_project' => $w['P1']->id()];
    self::assertTrue($manager->checkNamedRoute('view.worklog.project', $project, $w['M']));
    self::assertFalse($manager->checkNamedRoute('view.worklog.project', $project, $anonymous));
  }

  /**
   * The form destination accepts the four calendars and nothing else.
   */
  public function testDestinationAcceptsTheFourCalendars(): void {
    $w = $this->createTeamWorld();
    $this->container->get('router.builder')->rebuild();
    $ws = $w['W1']->getSlug();
    $accepted = [
      '/' . $ws . '/time?mode=day&date=2026-12-08&project=' . $w['P1']->id(),
      '/user/' . $w['M']->id() . '/time?mode=week&date=2026-12-08',
      '/' . $ws . '/team/' . $w['T1']->id() . '/time?mode=day&date=2026-12-08&person=' . $w['M']->id(),
      '/' . $ws . '/project/' . $w['P1']->id() . '/time?mode=day&date=2026-12-08&ticket=7',
      '/' . $ws . '/time?mode=week&date=2026-12-08&billing=billed',
    ];
    foreach ($accepted as $destination) {
      $request = Request::create('/time/add', 'GET', ['destination' => $destination]);
      self::assertSame($destination, WorklogOverviewDestination::fromRequest($request), $destination);
    }
    foreach ([
      'https://example.com/' . $ws . '/time',
      '//example.com/' . $ws . '/time',
      '/' . $ws . '/projects',
      '/time/submission/6b0f6a52-5e6d-4b9e-8f43-0c6a1f9d2a11',
      '/' . $ws . '/time?person=abc',
      '/' . $ws . '/time?mode=month',
      '/' . $ws . '/time?billing=paid',
    ] as $destination) {
      $request = Request::create('/time/add', 'GET', ['destination' => $destination]);
      self::assertNull(WorklogOverviewDestination::fromRequest($request), $destination);
    }
    $request = Request::create('/time/add', 'GET', ['destination' => '/' . $ws . '/time?mode=day&evil=1']);
    self::assertSame('/' . $ws . '/time?mode=day', WorklogOverviewDestination::fromRequest($request));
  }

  /**
   * DST, leap day and year-boundary weeks keep calendar allocation.
   */
  public function testCalendarBoundariesStayOnStoredDates(): void {
    $this->createRecorded($this->employee, [
      'work_date' => '2026-03-29',
      'duration_seconds' => 3600,
      'description' => 'DST spring',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-25',
      'duration_seconds' => 1800,
      'description' => 'DST autumn',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2028-02-29',
      'duration_seconds' => 7200,
      'description' => 'Leap day',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-12-28',
      'duration_seconds' => 600,
      'description' => 'Year start',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2027-01-03',
      'duration_seconds' => 1200,
      'description' => 'Year end',
    ]);

    $spring = $this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-03-29',
    ]);
    self::assertSame('1:00', $this->total($spring));

    $autumn = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-25',
    ]);
    self::assertSame('0:30', $this->total($autumn));

    $leap = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2028-02-29',
    ]);
    self::assertSame('2:00', $this->total($leap));

    $year = $this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-12-28',
    ]);
    self::assertSame('0:30', $this->total($year));
  }

  /**
   * Totals above 24 hours use exact minutes from large integer seconds.
   */
  public function testLargeDurationsDoNotTruncate(): void {
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 86400,
      'description' => 'Huge A',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 86400,
      'description' => 'Huge B',
    ]);
    $view = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
    ]);
    self::assertSame('48:00', $this->total($view));
  }

  /**
   * Billed rows show the badge and lock; drafts show none.
   */
  public function testBilledRowsShowTheBadgeAndLock(): void {
    $billed = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $draft = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 1800]);
    $this->putInSheet($billed, 'billed', 'INV-7');
    $this->putInSheet($draft, 'draft', NULL);
    $week = $this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05']));
    self::assertStringContainsString('billed · INV-7', $week);
    self::assertStringNotContainsString('name="cells[2026-10-05:' . $this->projectP->id() . ':0][duration]"', $week);
    self::assertStringContainsString('name="cells[2026-10-06:' . $this->projectP->id() . ':0][duration]"', $week);
    $day = $this->renderView($this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-05']));
    self::assertStringContainsString('billed · INV-7', $day);
    self::assertStringNotContainsString(Url::fromRoute('bb_track.worklog.edit', ['bb_track_worklog' => $billed->uuid()])->toString(), $day);
    $draft_day = $this->renderView($this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06']));
    // The Billing picker offers "billed" on every page; only the badge counts.
    self::assertStringNotContainsString('billed · ', $draft_day);
  }

  /**
   * A reference with markup characters is escaped exactly once.
   */
  public function testBilledBadgeEscapesTheReferenceOnce(): void {
    $billed = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->putInSheet($billed, 'billed', 'A&B');
    foreach (['week', 'day'] as $mode) {
      $html = $this->renderView($this->overview($this->employee, ['mode' => $mode, 'date' => '2026-10-05']));
      self::assertStringContainsString('billed · A&amp;B', $html, $mode);
      self::assertStringNotContainsString('A&amp;amp;B', $html, $mode);
    }
  }

  /**
   * The day list is tagged with its sheets (billing saves only the sheet).
   */
  public function testDayListCarriesTheSheetCacheTag(): void {
    $entry = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->putInSheet($entry, 'draft', NULL);
    $build = $this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-05'])->render('page');
    $this->container->get('renderer')->renderInIsolation($build);
    $fresh = Worklog::load($entry->id());
    self::assertInstanceOf(Worklog::class, $fresh);
    $sheet = $fresh->get('billing_sheet_id')->entity;
    self::assertNotNull($sheet);
    self::assertContains($sheet->getCacheTags()[0], $build['#cache']['tags']);
  }

  /**
   * Open carries a local overview destination that resets the page.
   */
  public function testOpenLinkCarriesOverviewDestination(): void {
    $entry = $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 3600,
      'description' => 'Open me',
    ]);
    $view = $this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
      'project' => (string) $this->projectP->id(),
    ], 0);
    $markup = $this->renderView($view);
    $edit = Url::fromRoute('bb_track.worklog.edit', [
      'bb_track_worklog' => $entry->uuid(),
    ])->toString();
    self::assertStringContainsString($edit, $markup);
    self::assertStringContainsString('destination=', $markup);
    self::assertStringContainsString('workspace-a/time', $markup);
    self::assertStringContainsString('mode%3Dday', $markup);
    self::assertStringContainsString('data-hx-boost="false"', $markup);
  }

  /**
   * The own week counts proposed time in its total; the day view does not.
   */
  public function testProposedTimeCountsInTheWeekOnly(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->proposedRow($this->employee, '2026-10-06', 7200);
    $week = ['mode' => 'week', 'date' => '2026-10-05'];
    self::assertSame('3:00', $this->total($this->overview($this->employee, $week)));
    self::assertSame(
      ['Proposed — not yet recorded', 'Recorded', 'Total'],
      array_slice(array_keys($this->sumRows($this->weekForm())), -3),
    );
    $day = $this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06']);
    self::assertSame('0:00', $this->total($day));
  }

  /**
   * The proposal card states entries, days, hours and when it was prepared.
   */
  public function testProposalCardStatesTheFacts(): void {
    $first = $this->proposedRow($this->employee, '2026-10-05', 5400);
    $this->proposedRow($this->employee, '2026-10-07', 7200, $this->projectQ);
    $this->createRecorded($this->employee, ['work_date' => '2026-10-08', 'duration_seconds' => 3600]);
    $prepared = (new \DateTimeImmutable('yesterday 08:12', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    \Drupal::database()->update('bb_track_worklog')->fields(['created' => $prepared])->condition('id', $first->id())->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache();

    $page = new Crawler($this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05'])));
    $card = $page->filter('section[aria-labelledby^="notice-card-"]');
    self::assertCount(1, $card);
    self::assertSame('Time proposal for review', trim($card->filter('h2')->text()));
    self::assertSame('Not booked', trim($card->filter('[data-badge]')->text()));
    self::assertSame('2 entries · Mon 5 – Wed 7 Oct · 3:30 h · prepared yesterday at 08:12 from your runs and activities', trim($card->filter('p')->text()));
    self::assertSame(
      ['Proposed — save or discard each day above its column', 'Recorded'],
      $card->filter('li')->each(static fn (Crawler $li): string => trim($li->text())),
    );
    self::assertStringContainsString('Discard proposal', $card->text());
    self::assertStringContainsString('proposed entries included', $page->filter('form.bb-track-week-form')->text());
  }

  /**
   * Only days with proposed time offer Save and Discard, named by day.
   */
  public function testOnlyProposedDaysOfferSaveAndDiscard(): void {
    $this->proposedRow($this->employee, '2026-10-05', 5400);
    $this->proposedRow($this->employee, '2026-10-07', 7200);
    $this->createRecorded($this->employee, ['work_date' => '2026-10-08', 'duration_seconds' => 3600]);
    $page = $this->week();
    self::assertSame(
      ['Save Mon 05', 'Discard Mon 05', 'Save Wed 07', 'Discard Wed 07'],
      $page->filter('table thead button')->each(static fn (Crawler $button): string => (string) $button->attr('aria-label')),
    );
    // Enter in a cell presses the form's first submit button.
    self::assertSame('Save week', $page->filter('form.bb-track-week-form [type="submit"]')->first()->attr('value'));
  }

  /**
   * Saving a day keeps what was typed on other days, right or wrong.
   */
  public function testSavedDayKeepsTypedValuesOfOtherDays(): void {
    $p = $this->projectP->id();
    $monday = $this->proposedRow($this->employee, '2026-10-05', 5400);
    $tuesday = $this->proposedRow($this->employee, '2026-10-06', 7200);
    $page = $this->week();
    $version = $tuesday->version();
    // Another tab changes Tuesday while the reader types there.
    Worklog::load($tuesday->id())->set('description', 'Other tab')->save();
    $page = $this->pressDay($page, 'save_day', '2026-10-05', ["2026-10-05:$p:0" => '1:15', "2026-10-06:$p:0" => 'abc']);
    self::assertSame('recorded', $this->stored($monday)->get('state')->value);
    self::assertEquals(4500, $this->stored($monday)->get('duration_seconds')->value);
    self::assertSame('proposed', $this->stored($tuesday)->get('state')->value);
    self::assertSame('abc', $page->filter("input[name=\"cells[2026-10-06:$p:0][duration]\"]")->attr('value'));
    self::assertSame($version, $page->filter("input[name=\"cells[2026-10-06:$p:0][version]\"]")->attr('value'));
    self::assertStringContainsString('Mon 05 saved: 1 entry, 1:15 h are recorded. The rest stays proposed.', $this->cardText($page));
    self::assertStringContainsString('1 entry · Tue 6 Oct · 2:00 h', $this->cardText($page));
    self::assertSame(['Save Tue 06', 'Discard Tue 06'], $page->filter('table thead button')->each(static fn (Crawler $button): string => (string) $button->attr('aria-label')));
    // The toolbar total already counts the shorter Monday.
    self::assertSame('11700', $page->filter('[data-sheet-sum="total"]')->first()->attr('data-sheet-seconds'));
  }

  /**
   * A wrong value on the saved day marks its cell and stores nothing.
   */
  public function testWrongValueOnTheSavedDayMarksItsCell(): void {
    $p = $this->projectP->id();
    $monday = $this->proposedRow($this->employee, '2026-10-05', 5400);
    $page = $this->pressDay($this->week(), 'save_day', '2026-10-05', [
      "2026-10-05:$p:0" => '25:61',
      "2026-10-06:$p:0" => '1:00',
    ]);
    self::assertSame('proposed', $this->stored($monday)->get('state')->value);
    $cell = $page->filter("input[name=\"cells[2026-10-05:$p:0][duration]\"]");
    self::assertSame('25:61', $cell->attr('value'));
    self::assertSame('true', $cell->attr('aria-invalid'));
    self::assertSame('1:00', $page->filter("input[name=\"cells[2026-10-06:$p:0][duration]\"]")->attr('value'));
    self::assertStringContainsString('Mon 05 was not saved.', $this->errors());
  }

  /**
   * Saving the last proposed day leaves the draft card with the result.
   */
  public function testSavingTheLastDayLeavesSubmittableWeek(): void {
    $this->proposedRow($this->employee, '2026-10-05', 5400);
    $card = $this->cardText($this->pressDay($this->week(), 'save_day', '2026-10-05'));
    self::assertStringContainsString('This week is not submitted', $card);
    self::assertStringContainsString('Mon 05 saved: 1 entry, 1:30 h are recorded.', $card);
    self::assertStringNotContainsString('stays proposed', $card);
  }

  /**
   * A discarded day offers Undo, which brings the same entries back.
   */
  public function testDiscardedDayCanBeUndone(): void {
    $p = $this->projectP->id();
    $q = $this->projectQ->id();
    // The only entry of its row: the row stays for the value typed beside it.
    $wednesday = $this->proposedRow($this->employee, '2026-10-07', 7200, $this->projectQ);
    $this->proposedRow($this->employee, '2026-10-05', 5400);
    $page = $this->pressDay($this->week(), 'discard_day', '2026-10-07', [
      "2026-10-06:$q:0" => '0:45',
      "2026-10-05:$p:0" => '1:00',
    ]);
    self::assertTrue((bool) $this->stored($wednesday)->get('voided')->value);
    self::assertStringContainsString('Wed 07 discarded · 1 proposed entry, 2:00 h', $page->filter('form.bb-track-week-form [role="status"]')->text());
    $undo = $page->filter('button[name="undo_day"]');
    self::assertSame('Undo discarding Wed 07', $undo->attr('aria-label'));
    self::assertSame('0:45', $page->filter("input[name=\"cells[2026-10-06:$q:0][duration]\"]")->attr('value'));
    self::assertSame('', (string) $page->filter("input[name=\"cells[2026-10-07:$q:0][duration]\"]")->attr('value'));

    $page = $this->pressDay($page, 'undo_day', '2026-10-07');
    self::assertFalse((bool) $this->stored($wednesday)->get('voided')->value);
    self::assertSame('2:00', $page->filter("input[name=\"cells[2026-10-07:$q:0][duration]\"]")->attr('value'));
    self::assertSame('0:45', $page->filter("input[name=\"cells[2026-10-06:$q:0][duration]\"]")->attr('value'));
    self::assertSame('1:00', $page->filter("input[name=\"cells[2026-10-05:$p:0][duration]\"]")->attr('value'));
    self::assertCount(0, $page->filter('button[name="undo_day"]'));
  }

  /**
   * A day's actions reach the proposed entry in a cell of several entries.
   */
  public function testDayActionsCoverCellsOfSeveralEntries(): void {
    $recorded = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $proposed = $this->proposedRow($this->employee, '2026-10-05', 1800);
    $cell = 'a[href*="/time/week/cell/2026-10-05/"]';
    $page = $this->pressDay($this->week(), 'discard_day', '2026-10-05');
    self::assertTrue((bool) $this->stored($proposed)->get('voided')->value);
    self::assertFalse((bool) $this->stored($recorded)->get('voided')->value);
    self::assertCount(0, $page->filter($cell));

    $page = $this->pressDay($page, 'undo_day', '2026-10-05');
    self::assertStringEndsWith('1:30, 2 entries, edit, proposed', (string) $page->filter($cell)->attr('aria-label'));

    $page = $this->pressDay($page, 'save_day', '2026-10-05');
    self::assertSame('recorded', $this->stored($proposed)->get('state')->value);
    self::assertStringEndsWith('1:30, 2 entries, edit', (string) $page->filter($cell)->attr('aria-label'));
    self::assertCount(0, $page->filter('button[name="save_day"]'));
  }

  /**
   * A day that changed since it was shown is neither saved nor discarded.
   */
  public function testOutdatedDayClickChangesNothing(): void {
    foreach (['save_day', 'discard_day'] as $index => $action) {
      $date = '2026-10-0' . (5 + $index);
      $row = $this->proposedRow($this->employee, $date, 5400);
      $page = $this->week();
      Worklog::load($row->id())->set('duration_seconds', 60)->save();
      $answer = $this->pressDay($page, $action, $date);
      self::assertStringContainsString('has changed since you opened it', $this->errors());
      self::assertSame('proposed', $this->stored($row)->get('state')->value);
      self::assertFalse((bool) $this->stored($row)->get('voided')->value);
      // The day shows what is stored, so a second click acts on what is seen.
      $key = $date . ':' . $this->projectP->id() . ':0';
      self::assertSame('0:01', $answer->filter("input[name=\"cells[$key][duration]\"]")->attr('value'));
    }
    // An Undo the page never offered.
    $this->pressDay($this->week(), 'undo_day', '2026-10-05');
    self::assertStringContainsString('Nothing was changed', $this->errors());
  }

  /**
   * The card counts the whole proposal and links its other weeks.
   */
  public function testCardNamesTheProposalsOtherWeeks(): void {
    $here = $this->proposedRow($this->employee, '2026-10-05', 5400);
    $this->joinProposal($here, '2026-09-28', 3600);
    $this->joinProposal($here, '2026-09-30', 1800);
    $page = $this->week();
    $card = $this->cardText($page);
    self::assertStringContainsString('3 entries · Mon 28 Sep – Mon 5 Oct · 3:00 h', $card);
    self::assertStringContainsString('1 of them is in this week. 2 entries (1:30 h) are in 28 Sep – 4 Oct and stay proposed until you save that week.', $card);
    $link = $page->filter('section[aria-labelledby^="notice-card-"] a')->reduce(static fn (Crawler $a): bool => str_starts_with($a->text(), 'Open '));
    self::assertStringStartsWith('Open 28 Sep – 4 Oct', $link->text());
    self::assertStringContainsString('mode=week&date=2026-09-28', (string) $link->attr('href'));
    self::assertStringContainsString('Saving records the 1 proposed entry of this week. The 2 entries of 28 Sep – 4 Oct stay proposed.', $page->filter('form.bb-track-week-form')->text());

    $page = $this->pressDay($page, 'discard_day', '2026-10-05');
    self::assertStringContainsString('None of them is in this week. 2 entries (1:30 h) are in 28 Sep – 4 Oct', $this->cardText($page));
    self::assertStringContainsString('Save week records every change of this week. The 2 entries of 28 Sep – 4 Oct stay proposed.', $page->filter('form.bb-track-week-form')->text());
  }

  /**
   * The card counts entries a filter hides and says they are not shown.
   */
  public function testCardSaysWhatFiltersHide(): void {
    $shown = $this->proposedRow($this->employee, '2026-10-05', 5400);
    $hidden = $this->joinProposal($shown, '2026-10-05', 1800, $this->projectQ);
    $query = ['project' => (string) $this->projectP->id()];
    $card = $this->cardText($this->week($query));
    self::assertStringContainsString('2 entries · Mon 5 Oct · 2:00 h', $card);
    self::assertStringContainsString('1 entry (0:30 h) of this week is not shown here', $card);
    // The day buttons act on the shown entries only.
    $this->pressDay($this->week($query), 'discard_day', '2026-10-05', [], $query);
    self::assertTrue((bool) $this->stored($shown)->get('voided')->value);
    self::assertFalse((bool) $this->stored($hidden)->get('voided')->value);
  }

  /**
   * The submission address leads its owner to the week of the first entry.
   */
  public function testSubmissionAddressLeadsToTheWeek(): void {
    $row = $this->proposedRow($this->employee, '2026-10-06', 5400);
    $this->week();
    $submission = $row->get('submission_id')->entity;
    self::assertInstanceOf(Submission::class, $submission);
    $target = fn (): string => (new SubmissionController($this->container->get('entity_type.manager'), $this->container->get('current_user')))->week($submission)->getTargetUrl();
    self::assertStringEndsWith('/' . $this->workspace->getSlug() . '/time?mode=week&date=2026-10-06', $target());
    // A second workspace: only the personal calendar shows everything.
    $other = $this->createForeignProject();
    $this->joinProposal($row, '2026-10-07', 1800, $other);
    self::assertStringEndsWith('/user/' . $this->employee->id() . '/time?mode=week&date=2026-10-06', $target());
    // Without entries it is the current week.
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog');
    $storage->delete($storage->loadByProperties(['submission_id' => $submission->id()]));
    self::assertStringEndsWith('/user/' . $this->employee->id() . '/time?mode=week', $target());
    self::assertFalse($submission->access('view', $this->peer));
  }

  /**
   * A saved proposal leaves a draft card on every visit until it is submitted.
   */
  public function testDraftCardStaysUntilTheWeekIsSubmitted(): void {
    $row = $this->proposedRow($this->employee, '2026-10-06', 7200);
    $this->createRecorded($this->employee, ['work_date' => '2026-10-07', 'duration_seconds' => 3600]);
    $key = '2026-10-06:' . $this->projectP->id() . ':0';
    $this->submitWeek([$key => ['duration' => '2:00', 'entry' => (string) $row->id(), 'version' => $row->version()]]);
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache();
    $query = ['mode' => 'week', 'date' => '2026-10-05'];
    $card = (new Crawler($this->renderView($this->overview($this->employee, $query))))->filter('section[aria-labelledby^="notice-card-"]');
    self::assertCount(1, $card);
    self::assertSame('This week is not submitted', trim($card->filter('h2')->text()));
    self::assertSame('Draft', trim($card->filter('[data-badge]')->text()));
    self::assertSame('1 entry recorded · 3:00 h this week · submit when the week is complete', trim($card->filter('p')->text()));
    self::assertStringContainsString('Submit week', $card->text());

    // An open proposal in the same week comes first: only one card shows.
    $this->proposedRow($this->employee, '2026-10-08', 1800);
    $both = new Crawler($this->renderView($this->overview($this->employee, $query)));
    self::assertSame(['Time proposal for review'], $both->filter('section[aria-labelledby^="notice-card-"] h2')->each(static fn (Crawler $h): string => trim($h->text())));
    \Drupal::database()->update('bb_track_worklog')->fields(['voided' => 1])->condition('work_date', '2026-10-08')->execute();

    $submission = Submission::load($row->get('submission_id')->target_id);
    self::assertInstanceOf(Submission::class, $submission);
    $submission->set('state', 'submitted')->save();
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache();
    self::assertStringNotContainsString('notice-card-', $this->renderView($this->overview($this->employee, $query)));
  }

  /**
   * An older page's "Submit week" is refused with a reason.
   */
  public function testOutdatedSubmitWeekSaysSo(): void {
    $row = $this->proposedRow($this->employee, '2026-10-05', 5400);
    $page = $this->pressDay($this->week(), 'save_day', '2026-10-05');
    $pairs = $page->filter('section[aria-labelledby^="notice-card-"] form')->filter('input, button')
      ->each(static fn (Crawler $input): string => rawurlencode((string) $input->attr('name')) . '=' . rawurlencode((string) $input->attr('value')));
    self::assertStringContainsString('submit_', implode('&', $pairs));
    $submission = Submission::load($row->get('submission_id')->target_id);
    self::assertInstanceOf(Submission::class, $submission);

    // The week holds an open proposal by now.
    $proposed = $this->proposedRow($this->employee, '2026-10-08', 1800);
    $this->post($pairs);
    self::assertSame(1, substr_count($this->errors(), 'This week has changed since you opened it.'));
    $this->container->get('entity_type.manager')->getStorage('bb_track_submission')->resetCache();
    self::assertSame('draft', Submission::load($submission->id())?->get('state')->value);
    self::assertSame('proposed', $this->stored($proposed)->get('state')->value);

    // The week was submitted by now: there is no card at all.
    $this->stored($proposed)->delete();
    $submission->set('state', 'submitted')->save();
    $this->post($pairs);
    self::assertSame(1, substr_count($this->errors(), 'This week has changed since you opened it.'));
  }

  /**
   * A week without a submission has no card.
   */
  public function testWeekWithoutSubmissionHasNoCard(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $view = $this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05']);
    self::assertStringNotContainsString('notice-card-', $this->renderView($view));
  }

  /**
   * Cells look proposed, recorded, empty or day off, without a text hint.
   */
  public function testCellsShowWhatTheirValueIs(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->proposedRow($this->employee, '2026-10-06', 7200);
    $this->createRecorded($this->employee, ['work_date' => '2026-10-10', 'duration_seconds' => 600]);
    $looks = function (): array {
      $form = $this->weekForm();
      return array_map(
        fn (string $day): string => $this->sheetCell($form, "2026-10-$day:" . $this->projectP->id() . ':0')['look'],
        ['05', '06', '07', '10', '11'],
      );
    };
    self::assertSame(['recorded', 'proposed', 'empty', 'recorded', 'empty'], $looks());
    $this->saveSchedule();
    self::assertSame(['recorded', 'proposed', 'empty', 'recorded', 'day_off'], $looks());
    self::assertArrayNotHasKey('hint', $this->sheetCell($this->weekForm(), '2026-10-06:' . $this->projectP->id() . ':0'));
  }

  /**
   * A row names its ticket, or its project, over key, project and customer.
   */
  public function testRowLabelsNameTicketProjectAndCustomer(): void {
    $tickets = [];
    foreach (['Seen ticket', 'Lost ticket'] as $title) {
      $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
        'title' => $title,
        'project_id' => $this->projectP->id(),
        'workflow' => 'bb_work',
      ]);
      $ticket->save();
      self::assertInstanceOf(BbTicketInterface::class, $ticket);
      $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'ticket_id' => $ticket->id()]);
      $tickets[] = $ticket;
    }
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->removeRowsOnly($tickets[1]);
    $labels = [];
    foreach ($this->weekForm()['sheet']['#props']['rows'] as $row) {
      if ($row['cells']['label']['kind'] === 'stack') {
        $labels[] = array_map(static fn (array $line): string => implode(' ', array_column($line, 'value')), $row['cells']['label']['lines']);
      }
    }
    $project = $this->projectP->label();
    self::assertEqualsCanonicalizing([
      ['Seen ticket', $tickets[0]->getIdentifier() . ' · ' . $project . ' · Customer P'],
      ['Unresolved ticket', $project . ' · Customer P'],
      [$project, 'No ticket · Customer P'],
    ], $labels);
  }

  /**
   * Day headers and sum rows show recorded, proposed and scheduled time.
   */
  public function testHeadersAndSumRowsFollowTheSchedule(): void {
    $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    $monday = (new \DateTimeImmutable($today))->modify('monday this week')->format('Y-m-d');
    $this->createRecorded($this->employee, ['work_date' => $monday, 'duration_seconds' => 3600]);
    $this->proposedRow($this->employee, $monday, 7200, $this->projectQ);

    $plain = $this->weekForm($monday);
    $column = $plain['sheet']['#props']['columns'][1];
    self::assertSame(['3:00', 10800, "day:$monday"], [$column['sublabel'], $column['seconds'], $column['sum']]);
    self::assertSame(['2:00', 7200], [$column['note_value'], $column['note_seconds']]);
    self::assertSame("proposed:$monday", $column['note_sum']);
    self::assertArrayNotHasKey('sublabel_note', $column);
    self::assertArrayNotHasKey('Schedule', $this->sumRows($plain));
    self::assertSame([$today], array_column(array_filter($plain['sheet']['#props']['columns'], static fn (array $c): bool => $c['current'] ?? FALSE), 'key'));

    $this->saveSchedule();
    $form = $this->weekForm($monday);
    $columns = $form['sheet']['#props']['columns'];
    self::assertSame('of 8:00', $columns[1]['sublabel_note']);
    self::assertSame('0:00', $columns[5]['sublabel']);
    self::assertSame('—', $columns[7]['sublabel']);
    self::assertArrayNotHasKey('sublabel_note', $columns[7]);
    $rows = $this->sumRows($form);
    self::assertSame(['Proposed — not yet recorded', 'Recorded', 'Total', 'Schedule'], array_slice(array_keys($rows), -4));
    self::assertSame(['2:00', '1:00', '3:00', '40:00'], array_column(array_column(array_slice($rows, -4), 'total'), 'value'));
    self::assertSame('total', $rows['Total']['total']['sum']);

    $toolbar = $this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => $monday]));
    self::assertMatchesRegularExpression('/Week total\s*3:00\s*of 40:00/', strip_tags($toolbar));
    self::assertCount(1, (new Crawler($toolbar))->filter('[role="search"] [data-sheet-sum="total"][data-sheet-seconds="10800"]'));
  }

  /**
   * The toolbar total equals the grid's Total under a filter and a submission.
   */
  public function testToolbarTotalEqualsTheGridTotal(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $proposed = $this->proposedRow($this->employee, '2026-10-06', 7200);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 1800,
      'project_id' => $this->projectQ->id(),
    ]);
    foreach ([
      '3:30' => [],
      '0:30' => ['project' => (string) $this->projectQ->id()],
      // The submission shows its rows with their other stored days.
      '3:00' => ['submission' => $proposed->get('submission_id')->entity->uuid()],
    ] as $total => $filter) {
      $markup = $this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05'] + $filter));
      self::assertSame([$total, $total], (new Crawler($markup))->filter('[data-sheet-sum="total"]')->each(static fn (Crawler $sum): string => trim($sum->text())));
    }
  }

  /**
   * A refused save keeps every value and explains each cell under its row.
   */
  public function testRefusedSaveExplainsEachCellUnderItsRow(): void {
    $p = (int) $this->projectP->id();
    $q = (int) $this->projectQ->id();
    $this->proposedRow($this->employee, '2026-10-05', 7200);
    $cells = [
      "2026-10-06:$p:0" => ['duration' => '1:75'],
      "2026-10-07:$p:0" => ['duration' => '0:30'],
      "2026-10-08:$q:0" => ['duration' => 'abc'],
    ];
    $refused = $this->submitWeek($cells);
    self::assertTrue($refused->isRebuilding());
    $messages = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    self::assertCount(1, $messages);
    self::assertStringContainsString('The week was not saved. Correct the marked cells; nothing was changed.', $messages[0]);
    self::assertStringContainsString('2 cells · your other changes are kept in the form until you save again.', $messages[0]);

    // A programmed submit does not rebuild, so build what the browser gets.
    $state = new FormState();
    $state->set('cell_errors', $refused->get('cell_errors'))->setUserInput(['cells' => $cells]);
    $state->addBuildInfo('args', [$this->weekSelection()]);
    $form = $this->container->get('form_builder')->buildForm(WorklogWeekForm::class, $state);
    $wrong = $this->sheetCell($form, "2026-10-06:$p:0");
    self::assertSame(['1:75', 'error'], [$wrong['value'], $wrong['look']]);
    self::assertSame("week-error-2026-10-06-$p-0", $wrong['described_by']);
    self::assertSame('0:30', $this->sheetCell($form, "2026-10-07:$p:0")['value']);
    // A refused cell brings its row along, even one the week does not store.
    self::assertSame('abc', $this->sheetCell($form, "2026-10-08:$q:0")['value']);
    $errors = array_merge(...array_column($form['sheet']['#props']['rows'], 'errors'));
    self::assertEqualsCanonicalizing(["week-error-2026-10-06-$p-0", "week-error-2026-10-08-$q-0"], array_column($errors, 'id'));
    self::assertStringStartsWith('Tue 06 · Enter duration as whole hours', $errors[array_search("week-error-2026-10-06-$p-0", array_column($errors, 'id'), TRUE)]['text']);
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadByProperties(['owner_user_id' => $this->employee->id()]);
    self::assertCount(1, $stored);
  }

  /**
   * A refused cell with several entries is marked and names its error line.
   */
  public function testRefusedCellWithSeveralEntriesIsMarked(): void {
    $this->proposedRow($this->employee, '2026-10-05', 7200);
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $key = '2026-10-05:' . $this->projectP->id() . ':0';
    $state = new FormState();
    $state->set('cell_errors', [$key => 'This project no longer takes time.']);
    $state->addBuildInfo('args', [$this->weekSelection()]);
    $form = $this->container->get('form_builder')->buildForm(WorklogWeekForm::class, $state);
    $page = new Crawler((string) $this->container->get('renderer')->renderInIsolation($form));
    $link = $page->filter('td a[aria-describedby]');
    self::assertCount(1, $link);
    self::assertStringContainsString('2 entries', (string) $link->attr('aria-label'));
    $described = explode(' ', (string) $link->attr('aria-describedby'));
    self::assertStringContainsString('no longer takes time', $page->filter('#' . end($described))->text());
  }

  /**
   * The team grid's day headers carry the day totals; no Total row repeats.
   */
  public function testTeamGridHeaderCarriesDayTotals(): void {
    $w = $this->createTeamWorld();
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-08', 'duration_seconds' => 3600]);
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-10', 'duration_seconds' => 1800]);
    $team = $this->calendar(
      'team',
      $w['L'],
      ['bb_team' => $w['T1'], 'bb_workspace' => $w['W1']],
      ['mode' => 'week', 'date' => '2026-12-08'],
    );
    $page = new Crawler($this->renderDisplay($team, 'team'));

    self::assertSame(
      ['Mon 07 0:00', 'Tue 08 1:00', 'Wed 09 0:00', 'Thu 10 0:30', 'Fri 11 0:00', 'Sat 12 0:00', 'Sun 13 0:00'],
      array_slice($page->filter('table thead th')->each(static fn (Crawler $th): string => trim((string) preg_replace('/\s+/', ' ', $th->text()))), 1, 7),
    );
    self::assertNotContains('Total', $page->filter('table tbody th[scope="row"]')->each(static fn (Crawler $th): string => trim($th->text())));
    self::assertSame(1, preg_match_all('/Week total\s*1:30/', $page->text()));
  }

  /**
   * A team lead sees neither a member's proposed rows nor their hours.
   */
  public function testLeadNeverSeesProposedTime(): void {
    $w = $this->createTeamWorld();
    $this->teamEntry('M', 'P1', ['work_date' => '2026-12-08', 'duration_seconds' => 3600]);
    $proposed = $this->teamEntry('M', 'P1', ['work_date' => '2026-12-09', 'duration_seconds' => 7200]);
    \Drupal::database()->update('bb_track_worklog')->fields(['state' => 'proposed'])->condition('id', $proposed->id())->execute();
    $team = $this->calendar(
      'team',
      $w['L'],
      ['bb_team' => $w['T1'], 'bb_workspace' => $w['W1']],
      ['mode' => 'week', 'date' => '2026-12-08'],
    );
    $markup = $this->renderDisplay($team, 'team');
    self::assertMatchesRegularExpression('/Week total\s*1:00/', strip_tags($markup));
    self::assertStringNotContainsString('Proposed', $markup);
    self::assertStringNotContainsString('bb-track-week-form', $markup);
  }

  /**
   * The week grid is a form only on the employee's own calendars.
   */
  public function testWeekGridIsEditableOnlyInPersonalContexts(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $workspace = $this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05']));
    self::assertStringContainsString('bb-track-week-form', $workspace);
    self::assertStringContainsString('name="cells[2026-10-05:' . $this->projectP->id() . ':0][duration]"', $workspace);
    self::assertStringContainsString('value="1:00"', $workspace);
    $personal = $this->calendar(
      'personal',
      $this->employee,
      ['user' => $this->employee],
      ['mode' => 'week', 'date' => '2026-10-05'],
    );
    self::assertStringContainsString('bb-track-week-form', $this->renderDisplay($personal, 'personal'));
    $foreign = $this->calendar(
      'personal',
      $this->peer,
      ['user' => $this->employee],
      ['mode' => 'week', 'date' => '2026-10-05'],
    );
    self::assertStringNotContainsString('bb-track-week-form', $this->renderDisplay($foreign, 'personal'));
  }

  /**
   * A cell with two entries shows sum and count and opens their dialog.
   */
  public function testCellWithSeveralEntriesOpensTheirDialog(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 600]);
    $page = new Crawler($this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05'])));
    self::assertCount(0, $page->filter('[name="cells[2026-10-05:' . $this->projectP->id() . ':0][duration]"]'));
    $link = $page->filter('a[href*="/time/week/cell/2026-10-05/' . $this->projectP->id() . '/0"]');
    self::assertCount(1, $link);
    self::assertStringContainsString('1:10', $link->text());
    self::assertStringEndsWith(': 1:10, 2 entries, edit', (string) $link->attr('aria-label'));
    self::assertStringContainsString('_wrapper_format=island_dialog', (string) $link->attr('data-hx-get'));
    parse_str((string) parse_url((string) $link->attr('href'), PHP_URL_QUERY), $query);
    self::assertIsString($query['destination'] ?? NULL);
    self::assertStringContainsString('date=2026-10-05', $query['destination']);
  }

  /**
   * One proposed entry among recorded ones draws the whole cell proposed.
   */
  public function testCellWithAnyProposedEntryLooksProposed(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $proposed = $this->proposedRow($this->employee, '2026-10-05', 1800);
    $submission = $proposed->get('submission_id')->entity;
    self::assertInstanceOf(Submission::class, $submission);
    foreach ([[], ['submission' => $submission->uuid()]] as $query) {
      $query += ['mode' => 'week', 'date' => '2026-10-05'];
      $page = new Crawler($this->renderView($this->overview($this->employee, $query)));
      $link = $page->filter('a[href*="/time/week/cell/"]');
      self::assertStringEndsWith('1:30, 2 entries, edit, proposed', (string) $link->attr('aria-label'));
      self::assertSame(isset($query['submission']), preg_match('/[?&]submission=/', (string) $link->attr('href')) === 1);
    }
  }

  /**
   * Another employee's proposal in the address shows nothing at all.
   */
  public function testForeignSubmissionFilterShowsNothing(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $foreign = $this->proposedRow($this->peer, '2026-10-06', 7200)->get('submission_id')->entity;
    $view = $this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-10-05',
      'submission' => $foreign->uuid(),
    ]);
    self::assertSame('0:00', $this->total($view));
    self::assertStringNotContainsString('Proposed', $this->renderView($view));
  }

  /**
   * An own proposal opens the week of its earliest entry, limited to it.
   */
  public function testSubmissionOpensItsWeek(): void {
    $this->createRecorded($this->employee, [
      'work_date' => '2026-08-05',
      'duration_seconds' => 3600,
      'project_id' => $this->projectQ->id(),
    ]);
    $row = $this->proposedRow($this->employee, '2026-08-04', 7200);
    $uuid = $row->get('submission_id')->entity->uuid();
    $markup = $this->renderView($this->overview($this->employee, ['mode' => 'week', 'submission' => $uuid]));
    $days = (new Crawler($markup))->filter('table thead th')->each(static fn (Crawler $th): string => trim((string) preg_replace('/\s+/', ' ', $th->text())));
    self::assertStringStartsWith('Mon 03', $days[1], 'The proposal opens the week of 2026-08-03.');
    self::assertStringStartsWith('Sun 09', $days[7]);
    self::assertStringContainsString('value="2:00"', $markup);
    // Rows of other projects stay out of the proposal's week.
    self::assertStringNotContainsString('value="1:00"', $markup);
    self::assertStringContainsString('Time proposal for review', $markup);
  }

  /**
   * The employee's day list shows their proposed entries with a badge.
   */
  public function testDayModeShowsOwnProposedRowWithBadge(): void {
    $this->proposedRow($this->employee, '2026-10-06', 7200);
    $day = $this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06']);
    self::assertCount(1, $day->result);
    self::assertStringContainsString('Proposed', $this->renderView($day));
  }

  /**
   * Saving the grid writes every cell; an invalid cell writes nothing.
   */
  public function testWeekFormSavesAllOrNothing(): void {
    $kept = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $proposed = $this->proposedRow($this->employee, '2026-10-06', 7200);
    $p = (int) $this->projectP->id();
    $cells = [
      "2026-10-05:$p:0" => ['duration' => '1:30', 'entry' => (string) $kept->id(), 'version' => $kept->version()],
      "2026-10-06:$p:0" => [
        'duration' => '2:00',
        'entry' => (string) $proposed->id(),
        'version' => $proposed->version(),
      ],
      "2026-10-07:$p:0" => ['duration' => 'abc'],
    ];
    $state = $this->submitWeek($cells);
    self::assertSame(['2026-10-07:' . $p . ':0'], array_keys($state->get('cell_errors')));
    self::assertEquals(3600, Worklog::load($kept->id())->get('duration_seconds')->value);
    $cells["2026-10-07:$p:0"]['duration'] = '0:15';
    $state = $this->submitWeek($cells);
    self::assertSame([], $state->get('cell_errors') ?? []);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog');
    $storage->resetCache();
    $reloaded_kept = Worklog::load($kept->id());
    $reloaded_proposed = Worklog::load($proposed->id());
    self::assertInstanceOf(Worklog::class, $reloaded_kept);
    self::assertInstanceOf(Worklog::class, $reloaded_proposed);
    $proposed_submission = $reloaded_proposed->get('submission_id')->entity;
    self::assertInstanceOf(Submission::class, $proposed_submission);
    self::assertEquals(5400, $reloaded_kept->get('duration_seconds')->value);
    self::assertSame('recorded', $reloaded_proposed->get('state')->value);
    self::assertSame('draft', $proposed_submission->get('state')->value);
    self::assertCount(3, $storage->loadByProperties(['owner_user_id' => $this->employee->id(), 'voided' => 0]));
  }

  /**
   * A filtered day offers Clear filters, which keeps the mode and date.
   */
  public function testFilteredDayOffersClearFilters(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 3600]);
    $plain = $this->renderView($this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06']));
    self::assertStringNotContainsString('Clear filters', $plain);
    $markup = $this->renderView($this->overview($this->employee, [
      'mode' => 'day',
      'date' => '2026-10-06',
      'project' => (string) $this->projectQ->id(),
    ]));
    self::assertMatchesRegularExpression('/href="[^"]*\\?mode=day&(amp;)?date=2026-10-06"[^>]*>\\s*(<[^>]+>\\s*)*Clear filters/', $markup);
  }

  /**
   * Save week books only the proposed cells the filtered grid showed.
   */
  public function testFilteredSaveLeavesHiddenProposalsProposed(): void {
    $shown = $this->proposedRow($this->employee, '2026-10-06', 7200);
    $hidden = $this->proposedRow($this->employee, '2026-10-07', 3600, $this->projectQ);
    $p = (int) $this->projectP->id();
    $state = $this->submitWeek([
      "2026-10-06:$p:0" => ['duration' => '2:00', 'entry' => (string) $shown->id(), 'version' => $shown->version()],
    ], ['project' => (string) $p]);
    self::assertSame([], $state->get('cell_errors') ?? []);
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog');
    $storage->resetCache();
    self::assertSame('recorded', Worklog::load($shown->id())->get('state')->value);
    self::assertSame('proposed', Worklog::load($hidden->id())->get('state')->value);
    $status = array_map('strval', $this->container->get('messenger')->messagesByType('status'));
    self::assertContains('Week saved: 1 change, 1 proposed entry recorded.', $status);
  }

  /**
   * A proposal's week shows the row's other stored days, so Save is not stale.
   */
  public function testProposalWeekShowsTheRowsOtherEntries(): void {
    $proposed = $this->proposedRow($this->employee, '2026-10-06', 7200);
    $manual = $this->createRecorded($this->employee, ['work_date' => '2026-10-07', 'duration_seconds' => 3600]);
    $uuid = $proposed->get('submission_id')->entity->uuid();
    $query = ['mode' => 'week', 'date' => '2026-10-05', 'submission' => $uuid];
    $this->overview($this->employee, $query);
    $state = new FormState();
    $state->addBuildInfo('args', [$this->selectionFor('workspace', $this->workspace, $this->employee, $query)]);
    $form = $this->container->get('form_builder')->buildForm(WorklogWeekForm::class, $state);
    $p = (int) $this->projectP->id();
    $cell = $this->sheetCell($form, "2026-10-07:$p:0");
    self::assertSame('1:00', $cell['value']);
    self::assertSame((string) $manual->id(), $cell['hidden']["cells[2026-10-07:$p:0][entry]"]);
  }

  /**
   * A refused stale cell keeps the posted version, so a retry fails again.
   */
  public function testStaleCellKeepsPostedVersion(): void {
    $row = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $key = '2026-10-05:' . $this->projectP->id() . ':0';
    $state = new FormState();
    $state->set('cell_errors', [$key => 'This entry changed. Reload the week.']);
    $posted = ['duration' => '2:00', 'entry' => (string) $row->id(), 'version' => 'posted-version'];
    $state->setUserInput(['cells' => [$key => $posted]]);
    $state->addBuildInfo('args', [$this->weekSelection()]);
    $form = $this->container->get('form_builder')->buildForm(WorklogWeekForm::class, $state);
    $cell = $this->sheetCell($form, $key);
    self::assertSame('posted-version', $cell['hidden']["cells[$key][version]"]);
    self::assertSame('2:00', $cell['value']);
    self::assertSame('error', $cell['look']);
    self::assertSame('This entry changed. Reload the week.', substr($form['sheet']['#props']['rows'][0]['errors'][0]['text'], strlen('Mon 05 · ')));
  }

  /**
   * A cell's Details opens the shared form in the dialog over the week.
   */
  public function testCellDetailsOpenInTheDialog(): void {
    $row = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $cell = $this->sheetCell($this->weekForm(), '2026-10-05:' . $this->projectP->id() . ':0');
    self::assertStringContainsString('/time/' . $row->uuid() . '/edit?destination=', $cell['url']);
    self::assertStringContainsString('_wrapper_format=island_dialog', $cell['hx']['get']);
    self::assertStringContainsString('destination=', $cell['hx']['get']);
    self::assertSame('#bakers-overlay', $cell['hx']['target']);
    self::assertSame('dialog:not(dialog dialog)', $cell['hx']['select']);
  }

  /**
   * Grid cells name the totals their typed value moves before Save.
   */
  public function testGridCarriesLiveSumKeys(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $this->proposedRow($this->employee, '2026-10-06', 7200);
    $p = (int) $this->projectP->id();
    $form = $this->weekForm();
    self::assertTrue($form['sheet']['#props']['live_sums']);
    $recorded = $this->sheetCell($form, "2026-10-05:$p:0");
    self::assertSame(["row:$p:0", 'day:2026-10-05', 'total', 'recorded:2026-10-05', 'recorded:total'], $recorded['sums']);
    self::assertSame(3600, $recorded['stored']);
    $proposed = $this->sheetCell($form, "2026-10-06:$p:0");
    self::assertSame(["row:$p:0", 'day:2026-10-06', 'total', 'proposed:2026-10-06', 'proposed:total'], $proposed['sums']);
    self::assertSame(7200, $proposed['stored']);
    self::assertSame(0, $this->sheetCell($form, "2026-10-07:$p:0")['stored']);
    $rows = $form['sheet']['#props']['rows'];
    $grid_row = current(array_filter($rows, static fn (array $row): bool => ($row['cells']['2026-10-05']['name'] ?? '') === "cells[2026-10-05:$p:0][duration]"));
    self::assertSame("row:$p:0", $grid_row['cells']['total']['sum']);
    self::assertSame(10800, $grid_row['cells']['total']['seconds']);
    $line = $this->sumRows($form)['Proposed — not yet recorded'];
    self::assertSame('proposed:2026-10-06', $line['2026-10-06']['sum']);
    self::assertSame(7200, $line['2026-10-06']['seconds']);
    self::assertSame('proposed:total', $line['total']['sum']);
  }

  /**
   * Add row opens a dialog; the row it chose appears as empty grid cells.
   */
  public function testAddRowOpensDialogAndShowsChosenRow(): void {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'Grid ticket',
      'project_id' => $this->projectP->id(),
      'workflow' => 'bb_work',
    ]);
    $ticket->save();
    $form = $this->weekForm();
    $add_row = current(array_filter(array_column(array_column($form['sheet']['#props']['rows'], 'cells'), 'label'), static fn (array $label): bool => $label['kind'] === 'action'));
    self::assertStringContainsString('/time/week/row?destination=', $add_row['href']);
    self::assertStringContainsString('_wrapper_format=island_dialog', $add_row['hx']['get']);
    $key = '2026-10-07:' . $this->projectP->id() . ':' . $ticket->id();
    $markup = $this->renderView($this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-10-05',
      'rows' => $this->projectP->id() . ':' . $ticket->id(),
    ]));
    self::assertStringContainsString('name="cells[' . $key . '][duration]"', $markup);
    $forged = $this->renderView($this->overview($this->employee, [
      'mode' => 'week',
      'date' => '2026-10-05',
      'rows' => $this->projectQ->id() . ':' . $ticket->id(),
    ]));
    self::assertStringNotContainsString(':' . $ticket->id() . '][duration]"', $forged);
  }

  /**
   * The Add row dialog returns to the week with the chosen row.
   */
  public function testAddRowFormReturnsWithTheChosenRow(): void {
    $p = (string) $this->projectP->id();
    $destination = '/workspace-a/time?mode=week&date=2026-10-05';
    $this->container->get('current_user')->setAccount($this->employee);
    $request = Request::create('/time/week/row?' . http_build_query(['destination' => $destination]), 'POST');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $state = new FormState();
    $state->setValues(['project' => [$p], 'ticket' => [], 'op' => 'Add row']);
    $this->container->get('form_builder')->submitForm(WorklogWeekRowForm::class, $state);
    self::assertSame([], $state->getErrors());
    // Core redirects to `destination`, so the chosen row is carried there.
    self::assertSame($destination . '&rows=' . $p . '%3A0', $request->query->get('destination'));
    $forbidden = new FormState();
    $forbidden->setValues(['project' => [(string) $this->projectQ->id() . '9'], 'ticket' => [], 'op' => 'Add row']);
    $this->container->get('form_builder')->submitForm(WorklogWeekRowForm::class, $forbidden);
    self::assertNotSame([], $forbidden->getErrors());
  }

  /**
   * The billing filter narrows day rows, the week total and the day sums.
   */
  public function testBillingFilterNarrowsRowsAndTotals(): void {
    $open = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 3600]);
    $draft = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 1800]);
    $billed = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 7200]);
    $this->putInSheet($draft, 'draft', NULL);
    $this->putInSheet($billed, 'billed', 'INV-7');
    $expected = ['open' => [$open, '1:00'], 'draft' => [$draft, '0:30'], 'billed' => [$billed, '2:00']];
    foreach ($expected as $status => [$entry, $total]) {
      $day = $this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06', 'billing' => $status]);
      self::assertSame([(int) $entry->id()], $this->rowIds($day), $status);
      self::assertSame($total, $this->total($day), $status);
      $week = $this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-06', 'billing' => $status]);
      self::assertSame($total, $this->total($week), $status);
    }
    $query = ['mode' => 'week', 'date' => '2026-10-06', 'billing' => 'billed'];
    $selection = $this->selectionFor('workspace', $this->workspace, $this->employee, $query);
    self::assertSame(['billing' => 'billed'], array_intersect_key($selection->query(), ['billing' => TRUE]));
    self::assertSame(7200, $this->container->get('bb_track.worklog_aggregates')->secondsByDay($selection)['2026-10-06']);
  }

  /**
   * Non-billable time counts in day and week totals, not in the open filter.
   */
  public function testNonBillableTimeCountsInTotalsNotInOpen(): void {
    $open = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 3600]);
    $free = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 1800]);
    $free = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($free->id());
    assert($free instanceof Worklog);
    $free->setNonBillable(TRUE)->save();
    foreach (['day', 'week'] as $mode) {
      $query = ['mode' => $mode, 'date' => '2026-10-06'];
      self::assertSame('1:30', $this->total($this->overview($this->employee, $query)), $mode);
      self::assertSame('1:00', $this->total($this->overview($this->employee, $query + ['billing' => 'open'])), $mode);
    }
    $day = ['mode' => 'day', 'date' => '2026-10-06', 'billing' => 'open'];
    self::assertSame([(int) $open->id()], $this->rowIds($this->overview($this->employee, $day)));
  }

  /**
   * A billing filter shows the own week read-only, as filtered as its total.
   */
  public function testBillingFilterShowsOwnWeekReadOnly(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 3600]);
    $billed = $this->createRecorded($this->employee, ['work_date' => '2026-10-05', 'duration_seconds' => 7200]);
    $this->putInSheet($billed, 'billed', 'INV-7');
    $query = ['mode' => 'week', 'date' => '2026-10-05', 'billing' => 'billed'];
    $markup = $this->renderView($this->overview($this->employee, $query));
    self::assertStringNotContainsString('bb-track-week-form', $markup);
    self::assertStringNotContainsString('1:00', strip_tags($markup));
    self::assertStringContainsString('2:00', strip_tags($markup));
  }

  /**
   * An unknown billing value matches nothing rather than everything.
   */
  public function testForgedBillingFilterInvalidates(): void {
    $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 3600]);
    foreach (['paid', 'Open', ['open']] as $forged) {
      $view = $this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06', 'billing' => $forged]);
      self::assertSame([], $this->rowIds($view), print_r($forged, TRUE));
      self::assertSame('0:00', $this->total($view), print_r($forged, TRUE));
    }
  }

  /**
   * Proposed time is no billing time: a billing filter hides it.
   */
  public function testBillingFilterHidesProposedRows(): void {
    $open = $this->createRecorded($this->employee, ['work_date' => '2026-10-06', 'duration_seconds' => 3600]);
    $proposed = $this->proposedRow($this->employee, '2026-10-06', 1800);
    $plain = $this->rowIds($this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06']));
    self::assertContains((int) $proposed->id(), $plain);
    $filtered = $this->overview($this->employee, ['mode' => 'day', 'date' => '2026-10-06', 'billing' => 'open']);
    self::assertSame([(int) $open->id()], $this->rowIds($filtered));
  }

  /**
   * Every calendar context offers the Billing picker.
   */
  public function testEveryContextOffersBillingPicker(): void {
    $w = $this->createTeamWorld();
    $this->teamEntry('L', 'P1');
    $query = ['mode' => 'day', 'date' => '2026-12-08'];
    foreach ([
      'page' => ['bb_workspace' => $w['W1']],
      'personal' => ['user' => $w['L']],
      'team' => ['bb_workspace' => $w['W1'], 'bb_team' => $w['T1']],
      'project' => ['bb_workspace' => $w['W1'], 'bb_project' => $w['P1']],
    ] as $display => $attributes) {
      $markup = $this->renderDisplay($this->calendar($display, $w['L'], $attributes, $query), $display);
      self::assertStringContainsString('name="billing"', $markup, $display);
    }
  }

  /**
   * The rendered own week of 2026-10-05.
   *
   * @param array<string, string> $filters
   *   Extra calendar query.
   */
  private function week(array $filters = []): Crawler {
    return new Crawler($this->renderView($this->overview($this->employee, ['mode' => 'week', 'date' => '2026-10-05'] + $filters)));
  }

  /**
   * Presses a day button of a rendered week as a browser does.
   *
   * @param \Symfony\Component\DomCrawler\Crawler $page
   *   The page that offers the button.
   * @param string $action
   *   The button's name.
   * @param string $date
   *   The button's value.
   * @param array<string, string> $typed
   *   Typed durations by cell key.
   * @param array<string, string> $filters
   *   Extra calendar query.
   *
   * @return \Symfony\Component\DomCrawler\Crawler
   *   The answering page.
   */
  private function pressDay(Crawler $page, string $action, string $date, array $typed = [], array $filters = []): Crawler {
    $pairs = [rawurlencode($action) . '=' . $date];
    $page->filter('form.bb-track-week-form input:not([type="submit"])')->each(static function (Crawler $input) use (&$pairs, $typed): void {
      $name = (string) $input->attr('name');
      $key = preg_match('/^cells\[(.+)\]\[duration\]$/', $name, $match) === 1 ? $match[1] : '';
      $pairs[] = rawurlencode($name) . '=' . rawurlencode($typed[$key] ?? (string) $input->attr('value'));
    });
    return $this->post($pairs, $filters);
  }

  /**
   * Posts form values to the own week of 2026-10-05.
   *
   * @param list<string> $pairs
   *   Encoded "name=value" pairs.
   * @param array<string, string> $filters
   *   Extra calendar query.
   *
   * @return \Symfony\Component\DomCrawler\Crawler
   *   The answering page.
   */
  private function post(array $pairs, array $filters = []): Crawler {
    parse_str(implode('&', $pairs), $post);
    $query = ['mode' => 'week', 'date' => '2026-10-05'] + $filters;
    $view = $this->overview($this->employee, $query);
    $stack = $this->container->get('request_stack');
    $get = $stack->getCurrentRequest();
    self::assertInstanceOf(Request::class, $get);
    $request = Request::create('/time?' . http_build_query($query), 'POST', $post);
    $request->attributes->add($get->attributes->all());
    $request->setSession($get->getSession());
    $stack->push($request);
    $this->container->get('messenger')->deleteAll();
    return new Crawler($this->renderView($view));
  }

  /**
   * The text of the week's card, on one line.
   */
  private function cardText(Crawler $page): string {
    return trim((string) preg_replace('/\s+/', ' ', $page->filter('section[aria-labelledby^="notice-card-"]')->text()));
  }

  /**
   * The error messages of the last request.
   */
  private function errors(): string {
    return strip_tags(implode(' ', array_map('strval', $this->container->get('messenger')->messagesByType('error'))));
  }

  /**
   * The entry as stored.
   */
  private function stored(Worklog $entry): Worklog {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->loadUnchanged($entry->id());
    self::assertInstanceOf(Worklog::class, $stored);
    return $stored;
  }

  /**
   * A project of a second workspace the employee leads too.
   */
  private function createForeignProject(): BbProjectInterface {
    $other = $this->container->get('entity_type.manager')
      ->getStorage('bb_workspace')
      ->create([
        'name' => 'Workspace B',
        'slug' => 'workspace-b',
        'owner_user_id' => $this->worldOwner->id(),
      ]);
    $other->save();
    self::assertInstanceOf(BbWorkspaceInterface::class, $other);
    $foreign_group = $this->createGroup('Foreign customer', $other);
    $project = $this->createProject('PRJF', $foreign_group);
    $this->addMembership($other, $this->employee, ['lead']);
    return $project;
  }

  /**
   * Adds a proposed entry to another entry's proposal.
   */
  private function joinProposal(Worklog $first, string $date, int $seconds, ?BbProjectInterface $project = NULL): Worklog {
    $this->container->get('current_user')->setAccount($this->employee);
    return $this->container->get('bb_track.activity_input')->input([
      'source_system' => 'test',
      'source_key' => 'joined-' . $date . '-' . $seconds,
      'source_version' => '1',
      'work_date' => $date,
      'description' => 'Proposed work',
      'project_id' => (int) ($project ?? $this->projectP)->id(),
      'duration_seconds' => $seconds,
      'submission_id' => (int) $first->get('submission_id')->target_id,
    ]);
  }

  /**
   * The built week form of the employee's week of a date.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function weekForm(string $date = '2026-10-05'): array {
    $state = new FormState();
    $state->addBuildInfo('args', [$this->weekSelection($date)]);
    $form = $this->container->get('form_builder')->buildForm(WorklogWeekForm::class, $state);
    self::assertSame('off', $form['#attributes']['autocomplete'] ?? NULL);
    return $form;
  }

  /**
   * The employee's own week of a date.
   */
  private function weekSelection(string $date = '2026-10-05'): WorklogSelection {
    $query = ['mode' => 'week', 'date' => $date];
    $this->overview($this->employee, $query);
    return $this->selectionFor('workspace', $this->workspace, $this->employee, $query);
  }

  /**
   * Saves the employee's schedule: 8:00 from Monday to Friday.
   */
  private function saveSchedule(): void {
    $this->container->get('current_user')->setAccount($this->employee);
    $this->container->get('bb_track.settings')->saveSchedule([28800, 28800, 28800, 28800, 28800, 0, 0], NULL);
  }

  /**
   * The sum rows below the grid's editable rows.
   *
   * @param array<string, mixed> $form
   *   The built week form.
   *
   * @return array<string, array<string, array<string, mixed>>>
   *   Cells keyed by the row's label.
   */
  private function sumRows(array $form): array {
    $rows = [];
    foreach ($form['sheet']['#props']['rows'] as $row) {
      if ($row['cells']['label']['kind'] === 'text') {
        $rows[$row['cells']['label']['value']] = $row['cells'];
      }
    }
    return $rows;
  }

  /**
   * One cell of the built week grid.
   *
   * @param array<string, mixed> $form
   *   The built week form.
   * @param string $key
   *   The cell key.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function sheetCell(array $form, string $key): array {
    $date = explode(':', $key)[0];
    foreach ($form['sheet']['#props']['rows'] as $row) {
      if (($row['cells'][$date]['name'] ?? '') === "cells[$key][duration]") {
        return $row['cells'][$date];
      }
    }
    self::fail("No grid cell $key.");
  }

  /**
   * Submits the employee's week form for the week of 2026-10-05.
   *
   * @param array<string, array<string, string>> $cells
   *   Submitted cells.
   * @param array<string, string> $filters
   *   Extra calendar query, such as a project filter.
   */
  private function submitWeek(array $cells, array $filters = []): FormStateInterface {
    $query = ['mode' => 'week', 'date' => '2026-10-05'] + $filters;
    $this->overview($this->employee, $query);
    $selection = $this->selectionFor('workspace', $this->workspace, $this->employee, $query);
    $state = new FormState();
    $state->setValues(['cells' => $cells, 'op' => 'Save week']);
    $this->container->get('form_builder')->submitForm(WorklogWeekForm::class, $state, $selection);
    return $state;
  }

  /**
   * A proposed row of an owner in a fresh proposal.
   */
  private function proposedRow(UserInterface $owner, string $date, int $seconds, ?BbProjectInterface $project = NULL): Worklog {
    $current = $this->container->get('current_user')->getAccount();
    $this->container->get('current_user')->setAccount($owner);
    $proposal = Submission::create(['state' => 'proposed']);
    $proposal->save();
    $row = $this->container->get('bb_track.activity_input')->input([
      'source_system' => 'test',
      'source_key' => 'proposal-' . $owner->id() . '-' . $date,
      'source_version' => '1',
      'work_date' => $date,
      'description' => 'Proposed work',
      'project_id' => (int) ($project ?? $this->projectP)->id(),
      'duration_seconds' => $seconds,
      'submission_id' => (int) $proposal->id(),
    ]);
    $this->container->get('current_user')->setAccount($current);
    return $row;
  }

  /**
   * Seeds the plan's canonical A/B week.
   */
  private function seedCanonicalWeek(): void {
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 4500,
      'description' => 'A P 1:15',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 2700,
      'description' => 'A P 0:45',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 1800,
      'project_id' => $this->projectQ->id(),
      'description' => 'A Q 0:30',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-11',
      'duration_seconds' => 7200,
      'description' => 'A P Sunday 2:00',
    ]);
    $this->createRecorded($this->employee, [
      'work_date' => '2026-10-12',
      'duration_seconds' => 14400,
      'description' => 'A P Monday 4:00',
    ]);
    $this->createRecorded($this->peer, [
      'work_date' => '2026-10-06',
      'duration_seconds' => 32400,
      'description' => 'B P 9:00',
    ]);
  }

  /**
   * Executes the shipped overview as an actor.
   *
   * @param \Drupal\user\UserInterface|null $account
   *   Acting account, or NULL to keep the current user.
   * @param array<string, mixed> $query
   *   Address query.
   * @param int $page
   *   Zero-based page.
   */
  private function overview(?UserInterface $account, array $query, int $page = 0): ViewExecutable {
    return $this->calendar('page', $account, ['bb_workspace' => $this->workspace], $query, $page);
  }

  /**
   * Executes one calendar display with route attributes as an actor.
   *
   * @param string $display
   *   Display id.
   * @param \Drupal\user\UserInterface|null $account
   *   Acting account, or NULL to keep the current user.
   * @param array<string, \Drupal\Core\Entity\EntityInterface> $attributes
   *   Route attributes, e.g. bb_workspace, bb_team, bb_project, user.
   * @param array<string, mixed> $query
   *   Address query.
   * @param int $page
   *   Zero-based page.
   */
  private function calendar(string $display, ?UserInterface $account, array $attributes, array $query, int $page = 0): ViewExecutable {
    if ($account instanceof UserInterface) {
      $this->container->get('current_user')->setAccount($account);
    }
    $query['page'] = (string) $page;
    $request = Request::create('/time', 'GET', $query);
    foreach ($attributes as $key => $entity) {
      $request->attributes->set($key, $entity);
    }
    $current = $this->container->get('request_stack')->getCurrentRequest();
    if ($current !== NULL && $current->hasSession()) {
      $request->setSession($current->getSession());
    }
    else {
      $request->setSession(new Session(new MockArraySessionStorage()));
    }
    $this->container->get('request_stack')->push($request);
    $view = Views::getView('worklog');
    self::assertInstanceOf(ViewExecutable::class, $view);
    self::assertTrue($view->setDisplay($display));
    $view->setExposedInput($query);
    $view->setCurrentPage($page);
    $view->get_total_rows = TRUE;
    $view->preExecute();
    $view->execute($display);
    return $view;
  }

  /**
   * Resolves a calendar selection as an actor.
   *
   * @param string $context
   *   Calendar context.
   * @param \Drupal\Core\Entity\EntityInterface $subject
   *   Context subject.
   * @param \Drupal\user\UserInterface $account
   *   Viewer.
   * @param array<string, string> $query
   *   Address query.
   */
  private function selectionFor(string $context, EntityInterface $subject, UserInterface $account, array $query): WorklogSelection {
    $this->container->get('current_user')->setAccount($account);
    return $this->container->get('bb_track.worklog_calendar')->selection($context, $subject, $account, $query);
  }

  /**
   * Row entity ids of an executed view.
   *
   * @return list<int>
   *   Ids in result order.
   */
  private function rowIds(ViewExecutable $view): array {
    return array_values(array_map(static fn ($row): int => (int) $row->_entity->id(), $view->result));
  }

  /**
   * Renders an executed display.
   */
  private function renderDisplay(ViewExecutable $view, string $display): string {
    $build = $view->render($display);
    self::assertIsArray($build);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Reads the formatted total from the executed view.
   */
  private function total(ViewExecutable $view): string {
    // The toolbar sets the week total's label and value in separate elements.
    $markup = strip_tags($this->renderView($view));
    // Day mode states the period total; week mode shows the week total once.
    if (preg_match('/Total recorded time:\s*(\d+:\d{2})/', $markup, $matches) === 1) {
      return $matches[1];
    }
    self::assertSame(1, preg_match_all('/Week total\s*(\d+:\d{2})/', $markup, $matches));
    return $matches[1][0];
  }

  /**
   * Renders an executed view.
   */
  private function renderView(ViewExecutable $view): string {
    $build = $view->render('page');
    self::assertIsArray($build);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Creates a recorded row.
   *
   * @param \Drupal\user\UserInterface $owner
   *   Row owner.
   * @param array<string, mixed> $values
   *   Field overrides.
   */
  private function createRecorded(UserInterface $owner, array $values = []): Worklog {
    $entry = Worklog::create([
      'owner_user_id' => $owner->id(),
      'work_date' => $values['work_date'] ?? '2026-10-06',
      'timezone' => $values['timezone'] ?? 'UTC',
      'duration_seconds' => $values['duration_seconds'] ?? 5400,
      'description' => $values['description'] ?? 'Review changes',
      'derivation' => 'manual',
      'state' => $values['state'] ?? 'recorded',
      'project_id' => $values['project_id'] ?? $this->projectP->id(),
      'ticket_id' => $values['ticket_id'] ?? NULL,
    ]);
    LegacyWorklogFixture::save($entry);
    self::assertInstanceOf(Worklog::class, $entry);
    return $entry;
  }

  /**
   * Puts a worklog in a sheet of the given state, as the billing service would.
   */
  private function putInSheet(Worklog $entry, string $state, ?string $reference): void {
    $sheet = BillingSheet::create([
      'workspace_id' => $this->workspace->id(),
      'account_id' => 1,
      'number' => 'BS-2026-' . $entry->id(),
      'sequence' => $entry->id(),
      'period_from' => '2026-10-01',
      'period_to' => '2026-10-31',
      'state' => $state,
      'external_reference' => $reference,
      'owner_user_id' => $this->employee->id(),
    ]);
    $sheet->save();
    $this->container->get('database')->update('bb_track_worklog')
      ->fields(['billing_sheet_id' => $sheet->id(), 'billing_status' => $state])->condition('id', $entry->id())->execute();
    $this->container->get('entity_type.manager')->getStorage('bb_track_worklog')->resetCache([$entry->id()]);
  }

  /**
   * Creates a group in a workspace.
   */
  private function createGroup(string $name, ?BbWorkspaceInterface $workspace = NULL): BbGroupInterface {
    $group = $this->container->get('entity_type.manager')
      ->getStorage('bb_group')
      ->create([
        'name' => $name,
        'workspace_id' => ($workspace ?? $this->workspace)->id(),
        'owner_user_id' => $this->worldOwner->id(),
      ]);
    $group->save();
    self::assertInstanceOf(BbGroupInterface::class, $group);
    return $group;
  }

  /**
   * Creates a project in a group.
   */
  private function createProject(string $key, BbGroupInterface $group): BbProjectInterface {
    // A team, so the project is not private to the world owner.
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')->create([
      'name' => $key . ' crew',
      'workspace_id' => $group->get('workspace_id')->target_id,
      'owner_user_id' => $this->worldOwner->id(),
    ]);
    $team->save();
    $project = $this->container->get('entity_type.manager')
      ->getStorage('bb_project')
      ->create([
        'name' => $key,
        'key' => $key,
        'owner_user_id' => $this->worldOwner->id(),
        'group_id' => $group->id(),
        'teams' => [$team->id()],
      ]);
    $project->save();
    self::assertInstanceOf(BbProjectInterface::class, $project);
    $this->attachBillingAccount($project);
    return $project;
  }

  /**
   * Loads the shipped overview View.
   */
  private function installShippedView(): void {
    $path = dirname(__DIR__, 7) . '/recipes/bakers/config/views.view.worklog.yml';
    self::assertFileExists($path);
    $data = Yaml::parseFile($path);
    self::assertIsArray($data);
    $this->container->get('entity_type.manager')->getStorage('view')->create($data)->save();
  }

  /**
   * Registers the My work page so local tasks resolve.
   */
  private function installMinimalMyWorkView(): void {
    $this->container->get('entity_type.manager')->getStorage('view')->create([
      'id' => 'tickets',
      'base_table' => 'users_field_data',
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [],
        ],
        'my_work' => [
          'display_plugin' => 'page',
          'id' => 'my_work',
          'display_title' => 'My work',
          'position' => 1,
          'display_options' => [
            'path' => '_workspace/%bb_workspace/tickets',
          ],
        ],
      ],
    ])->save();
  }

}
