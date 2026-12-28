<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Controller\BbStatsController;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\Statistics\InsightsFixtureTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Covers Team › Stats: the workspace Insights limited to the team's projects.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TeamStatsRouteTest extends KernelTestBase {

  use OgScopeFixtureTrait;
  use UserCreationTrait;
  use InsightsFixtureTrait;

  private const ROUTE = 'bb_core.bb_team.stats';

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og',
    'ui_patterns', 'bb_core',
  ];

  /**
   * The workspace holding the teams.
   */
  private BbWorkspaceInterface $north;

  /**
   * The team whose Stats tab is under test.
   */
  private BbTeamInterface $crew;

  /**
   * Another team of the workspace; it shares one project with the crew.
   */
  private BbTeamInterface $other;

  /**
   * The crew's own project.
   */
  private BbProjectInterface $atlas;

  /**
   * The project of both teams.
   */
  private BbProjectInterface $shared;

  /**
   * The other team's own project.
   */
  private BbProjectInterface $pfiff;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_team',
      'bb_project', 'bb_conductor', 'bb_ticket', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->installOgScopeFixture();
    $this->container->get('router.builder')->rebuild();
    $this->createUser([], 'uid1-dummy');
    $this->north = $this->workspace('North', 'north');
    $this->installInsightsFigures();
    $this->crew = $this->team('Design crew');
    $this->other = $this->team('Other crew');
    $this->atlas = $this->project('atlas', [$this->crew]);
    $this->shared = $this->project('shared', [$this->crew, $this->other]);
    $this->pfiff = $this->project('pfiff', [$this->other]);
  }

  /**
   * The tab is the Insights page, not the old figure list.
   */
  public function testPageShowsInsightsNotOldList(): void {
    $this->closeTickets();
    $build = $this->page($this->crew, []);
    $range = $this->components($build, 'bb_theme:period-range')[0]['#props'];
    self::assertSame('month', $range['kind']);
    self::assertSame($this->path($this->crew), $range['action']);
    self::assertSame('stats', $build['#attributes']['data-bakers-tab-body']);
    self::assertCount(4, $this->components($build, 'bb_theme:stat-tile'));
    self::assertCount(1, $this->components($build, 'bb_theme:flow-chart'));
    $json = json_encode($build, JSON_THROW_ON_ERROR);
    foreach (['Tickets trend', 'Team members', 'Team projects'] as $text) {
      self::assertStringNotContainsString($text, $json);
    }
  }

  /**
   * Every figure equals the workspace Insights with the team selected.
   *
   * Only the workspace's intro lines over its tables are missing on a team.
   * The shared project counts fully; the other team's project not at all.
   */
  public function testFiguresEqualWorkspaceInsightsWithTeamFilter(): void {
    $this->closeTickets();
    $team = $this->path($this->crew);
    foreach ([[], ['period' => 'all']] as $period) {
      $tab = $this->figures($this->page($this->crew, $period === [] ? [] : ['filter' => $period]), $team);
      $insights = $this->figures($this->insights(['filter' => $period + ['team' => [$this->crew->uuid()]]]), '/north/insights');
      self::assertNotSame([], $this->components($tab, 'bb_theme:stat-tile'));
      self::assertStringNotContainsString('Sort by any column', json_encode($tab, JSON_THROW_ON_ERROR));
      self::assertStringNotContainsString('Workspace leads only', json_encode($tab, JSON_THROW_ON_ERROR));
      self::assertSame($this->withoutIntroLines($insights), $tab, 'Period ' . ($period['period'] ?? 'month'));
    }
    self::assertNotSame(
      $this->figures($this->insights([]), '/north/insights'),
      $this->figures($this->page($this->crew, []), $team),
      'The team does not see the whole workspace.',
    );
  }

  /**
   * The team is fixed; the project filter offers the team's projects only.
   */
  public function testTeamIsFixedAndProjectsAreTheTeams(): void {
    $this->closeTickets();
    $build = $this->page($this->crew, []);
    self::assertSame(['Project · All', 'Person · All'], $this->pickerLabels($build));
    $panel = $this->components($build, 'bb_theme:option_list')[0]['#props'];
    self::assertSame('filter[project]', $panel['input_name']);
    self::assertSame(['atlas', 'shared'], array_column($panel['options'], 'label'));

    // Another team or the other team's project in the address is dropped.
    $team = $this->path($this->crew);
    $foreign = $this->page($this->crew, [
      'filter' => [
        'team' => [$this->other->uuid()],
        'project' => [$this->pfiff->uuid()],
      ],
    ]);
    self::assertSame(['Project · All', 'Person · All'], $this->pickerLabels($foreign));
    foreach (['bb_theme:stat-tile', 'bb_theme:flow-chart'] as $figure) {
      self::assertSame($this->components($build, $figure), $this->components($foreign, $figure), $figure);
    }
    self::assertArrayNotHasKey('params', $this->components($foreign, 'bb_theme:period-range')[0]['#props']);

    // Clear drops the project and keeps the period; the team stays the route's.
    $picked = $this->page($this->crew, ['filter' => ['period' => 'year', 'project' => [$this->atlas->uuid()]]]);
    self::assertSame('Project · atlas', $this->pickerLabels($picked)[0]);
    $chips = $this->components($picked, 'bb_theme:active-filters')[0]['#props']['facets'];
    self::assertSame(['Project'], array_column($chips, 'field'));
    $clear = array_values(array_filter($this->components($picked, 'bb_theme:button'), static fn(array $button): bool => $button['#props']['label'] === 'Clear filters'));
    self::assertSame($team . '?filter%5Bperiod%5D=year', $clear[0]['#props']['href']);
    $attributes = $picked['controls']['#slots']['content']['bar']['#slots']['controls']['#attributes'];
    self::assertSame($team, $attributes['data-hx-get']);
    self::assertSame(
      [
        '#insights-filter-project',
        '#insights-filter-user',
        '#insights-period',
        '#insights-clear',
        '#insights-chips',
        '#insights-filters-opener',
      ],
      explode(',', $attributes['data-hx-select-oob']),
    );
  }

  /**
   * A contributor reaches the tab without a lead figure; outsiders are 403.
   */
  public function testContributorSeesNoLeadFiguresOutsiderIs403(): void {
    $this->closeTickets();
    $contributor = $this->member($this->north, 'north-contributor', ['contributor']);
    self::assertTrue($this->access($this->lead())->isAllowed());
    self::assertTrue($this->access($contributor)->isAllowed());
    $build = $this->page($this->crew, [], $contributor);
    // Core's zone slot refuses a body holding an empty child.
    self::assertTrue(Element::isRenderArray($build), 'The body is a valid slot value.');
    self::assertSame([], $this->components($build, 'bb_theme:stat-tile'));
    self::assertStringContainsString('There are no statistics to show here.', json_encode($build, JSON_THROW_ON_ERROR));
    // No figure, so no filter or period either: their counts are figures too.
    self::assertSame([], $this->components($build, 'bb_theme:option_list'));
    self::assertSame([], $this->components($build, 'bb_theme:period-range'));

    $south = $this->member($this->workspace('South', 'south'), 'south-contributor', ['contributor']);
    self::assertTrue($this->access($south)->isForbidden());
    self::assertFalse($this->access($this->createUser([], 'no-bakery'))->isAllowed());
  }

  /**
   * Without projects or closed tickets the team shows the empty state.
   */
  public function testEmptyStateForTeamWithoutProjectsOrClosedTickets(): void {
    $empty = $this->team('Empty crew');
    foreach ([$empty, $this->crew] as $team) {
      $build = $this->page($team, []);
      self::assertTrue(Element::isRenderArray($build), 'The body is a valid slot value.');
      self::assertSame([], $this->components($build, 'bb_theme:stat-tile'));
      $zones = $this->components($build, 'bb_theme:zone');
      $headings = array_map(static fn(array $zone): string => (string) ($zone['#slots']['heading']['#plain_text'] ?? ''), $zones);
      self::assertCount(1, preg_grep('/^No closed tickets in .+ yet$/', $headings) ?: []);
      $descriptions = implode(' ', array_map(static fn(array $zone): string => (string) ($zone['#props']['description'] ?? ''), $zones));
      self::assertStringContainsString("tickets of {$team->label()}'s projects", $descriptions);
      $button = $this->components($build, 'bb_theme:button')[0]['#props'];
      self::assertSame('Open team', $button['label']);
      self::assertSame($team->toUrl()->toString(), $button['href']);
    }
  }

  /**
   * Closes tickets this month in every project, assigned to a crew member.
   */
  private function closeTickets(): void {
    $alice = $this->member($this->north, 'Alice', ['member']);
    $this->addMembership($this->crew, $alice, ['member']);
    $closed = [[$this->atlas, 2, $alice], [$this->shared, 1, NULL], [$this->pfiff, 5, NULL]];
    foreach ($closed as [$project, $count, $assignee]) {
      for ($i = 0; $i < $count; $i++) {
        $now = $this->container->get('datetime.time')->getRequestTime();
        $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
          'workflow' => 'bb_work',
          'title' => 'closed-' . $i,
          'project_id' => $project->id(),
          'assignee_user_id' => $assignee?->id(),
          'created' => $now - 120,
          'closed' => TRUE,
          'closed_date' => $now - 60,
        ])->save();
      }
    }
  }

  /**
   * Renders a team's Stats tab.
   *
   * @param \Drupal\bb_core\Entity\BbTeamInterface $team
   *   The team.
   * @param array<string, mixed> $query
   *   The request query.
   * @param \Drupal\user\UserInterface|null $account
   *   The viewer; the workspace lead when NULL.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  private function page(BbTeamInterface $team, array $query, ?UserInterface $account = NULL): array {
    $this->setCurrentUser($account ?? $this->lead());
    $route = $this->container->get('router.route_provider')->getRouteByName(self::ROUTE);
    $request = $this->request($this->path($team), $query);
    $parameters = ['bb_workspace' => $this->north, 'bb_team' => $team];
    $raw = ['bb_workspace' => 'north', 'bb_team' => (string) $team->id()];
    $match = new RouteMatch(self::ROUTE, $route, $parameters, $raw);
    // The page body inside its canvas › zone frame.
    return BbStatsController::create($this->container)->teamStats($match, $request)['#slots']['main']['#slots']['content'];
  }

  /**
   * Renders the north Insights page as its lead.
   *
   * @param array<string, mixed> $query
   *   The request query.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  private function insights(array $query): array {
    $this->setCurrentUser($this->lead());
    $route = $this->container->get('router.route_provider')->getRouteByName('bb_core.workspace.insights');
    $request = $this->request('/north/insights', $query);
    $match = new RouteMatch('bb_core.workspace.insights', $route, ['bb_workspace' => $this->north], ['bb_workspace' => 'north']);
    return BbStatsController::create($this->container)->insights($match, $request)['#slots']['main']['#slots']['content'];
  }

  /**
   * A GET request carrying the current session, pushed on the stack.
   *
   * @param string $path
   *   The path.
   * @param array<string, mixed> $query
   *   The query.
   */
  private function request(string $path, array $query): Request {
    $request = Request::create($path, 'GET', $query);
    // One clock for all renders: figures print the request time by the minute.
    $request->server->set('REQUEST_TIME', $this->container->get('datetime.time')->getRequestTime());
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $this->container->get('request_stack')->push($request);
    return $request;
  }

  /**
   * The figures region with the page path and team filter normalised away.
   *
   * @param array<string, mixed> $build
   *   The page.
   * @param string $path
   *   The page path.
   *
   * @return array<mixed>
   *   The figures render array.
   */
  private function figures(array $build, string $path): array {
    $json = json_encode($build['content']['figures'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $json = str_replace($path, '/PAGE', $json);
    $json = (string) preg_replace('/filter%5Bteam%5D%5B\d*%5D=' . $this->crew->uuid() . '(&amp;|&)?/', '', $json);
    return json_decode(str_replace('/PAGE?"', '/PAGE"', $json), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Empties the workspace page's intro lines, which a team's page leaves out.
   *
   * @param array<mixed> $build
   *   The figures render array.
   *
   * @return array<mixed>
   *   The same array without the lines.
   */
  private function withoutIntroLines(array $build): array {
    array_walk_recursive($build, static function (mixed &$value, int|string $key): void {
      if ($key === 'description' && preg_match('/Sort by any column|Workspace leads only/', (string) $value) === 1) {
        $value = '';
      }
    });
    return $build;
  }

  /**
   * The team tab's path.
   */
  private function path(BbTeamInterface $team): string {
    return $team->toUrl()->toString() . '/stats';
  }

  /**
   * The workspace lead.
   */
  private function lead(): UserInterface {
    $leads = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'north-lead']);
    $lead = reset($leads);
    return $lead instanceof UserInterface ? $lead : $this->member($this->north, 'north-lead', ['lead']);
  }

  /**
   * The filter buttons as "label · value".
   *
   * @param array<string, mixed> $build
   *   The page.
   *
   * @return list<string>
   *   The button texts.
   */
  private function pickerLabels(array $build): array {
    return array_values(array_map(
      static fn(array $picker): string => $picker['#props']['label'] . ' · ' . $picker['#props']['value_label'],
      $this->components($build, 'bb_theme:option_picker'),
    ));
  }

  /**
   * Every component render array of one id, depth first.
   *
   * @param array<mixed> $build
   *   A render array.
   * @param string $id
   *   The component id.
   *
   * @return array<int, array<string, mixed>>
   *   The matching render arrays.
   */
  private function components(array $build, string $id): array {
    $found = ($build['#component'] ?? NULL) === $id ? [$build] : [];
    foreach ($build as $value) {
      if (is_array($value)) {
        array_push($found, ...$this->components($value, $id));
      }
    }
    return $found;
  }

  /**
   * The access result for the crew's Stats tab.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The result.
   */
  private function access(mixed $account): mixed {
    return $this->container->get('access_manager')->checkNamedRoute(self::ROUTE, $this->crew->toUrl()->getRouteParameters(), $account, TRUE);
  }

  /**
   * Creates a workspace with a slug.
   */
  private function workspace(string $name, string $slug): BbWorkspaceInterface {
    $workspace = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => $name, 'slug' => $slug]);
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $workspace->save();
    return $workspace;
  }

  /**
   * Creates a team in the north workspace.
   */
  private function team(string $name): BbTeamInterface {
    $team = $this->container->get('entity_type.manager')->getStorage('bb_team')
      ->create(['name' => $name, 'workspace_id' => $this->north->id()]);
    self::assertInstanceOf(BbTeamInterface::class, $team);
    $team->save();
    return $team;
  }

  /**
   * Creates a north project of the given teams.
   *
   * @param string $name
   *   The project name.
   * @param array<\Drupal\bb_core\Entity\BbTeamInterface> $teams
   *   The project's teams.
   */
  private function project(string $name, array $teams): BbProjectInterface {
    $storage = $this->container->get('entity_type.manager');
    $group = $storage->getStorage('bb_group')->create(['name' => $name . '-group', 'workspace_id' => $this->north->id()]);
    $group->save();
    $project = $storage->getStorage('bb_project')->create([
      'name' => $name,
      'group_id' => $group->id(),
      'teams' => array_map(static fn(BbTeamInterface $team): int => (int) $team->id(), $teams),
    ]);
    self::assertInstanceOf(BbProjectInterface::class, $project);
    $project->save();
    return $project;
  }

  /**
   * Creates an account with ranks in a workspace.
   *
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $workspace
   *   The workspace.
   * @param string $name
   *   The account name.
   * @param array<string> $ranks
   *   The OG role names.
   */
  private function member(BbWorkspaceInterface $workspace, string $name, array $ranks): UserInterface {
    $account = $this->createUser([], $name);
    $this->addMembership($workspace, $account, $ranks);
    return $account;
  }

}
