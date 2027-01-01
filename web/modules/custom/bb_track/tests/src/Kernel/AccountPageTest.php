<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Routing\RouteMatch;
use Drupal\bb_core\Access\BbWorkspaceAccessCheck;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Controller\AccountPageController;
use Drupal\bb_track\Plugin\UiPatterns\Source\AccountHeaderSource;
use Drupal\user\UserInterface;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Yaml\Yaml;

/**
 * The page of one billing account, its header and the release of a fee.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountPageTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  private const string ROUTE = 'bb_track.account_page';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['views', 'ui_patterns'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    $this->installConfig(['system', 'user']);
    $this->config('system.date')->set('timezone.default', 'Pacific/Auckland')->save();
    $clock = $this->createStub(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(strtotime('2026-08-31 20:00:00 UTC'));
    $clock->method('getCurrentTime')->willReturn(strtotime('2026-08-31 20:00:00 UTC'));
    $this->container->set('datetime.time', $clock);
    // Built with the real clock when setUp saved the account.
    $this->container->set('bb_track.account_fees', NULL);
    // The Projects crumb links the shipped list; only its path matters here.
    $path = Yaml::parseFile(dirname($this->root) . '/config/sync/views.view.projects.yml')['display']['workspace_list']['display_options']['path'];
    $display = static fn (string $id, array $options): array => [
      'id' => $id,
      'display_title' => $id,
      'display_plugin' => $id === 'default' ? 'default' : 'page',
      'position' => 0,
      'display_options' => $options,
    ];
    View::create([
      'id' => 'projects',
      'base_table' => 'users_field_data',
      'display' => [
        'default' => $display('default', ['access' => ['type' => 'none']]),
        'workspace_list' => $display('workspace_list', ['path' => $path]),
      ],
    ])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A lead opens the page, others do not; a foreign workspace path is a 404.
   */
  public function testRouteAccess(): void {
    $south = $this->south();
    $outsider = $this->createUser([], 'south-lead');
    $this->addMembership($south, $outsider, ['lead']);
    self::assertTrue($this->access($this->employee)->isAllowed());
    foreach (['member', 'guest'] as $rank) {
      $user = $this->createUser([], 'week-' . $rank);
      $this->addMembership($this->fixtureWorkspace(), $user, [$rank]);
      $denied = $this->access($user);
      self::assertFalse($denied->isAllowed(), $rank);
      self::assertNotSame(BbWorkspaceAccessCheck::WORKSPACE_MISMATCH_REASON, $this->reason($denied), $rank);
      // The shell also draws on the 403 page: its header must stay empty.
      $this->container->get('current_user')->setAccount($user);
      self::assertSame([], $this->header('subline'), $rank);
    }
    self::assertFalse($this->access($outsider)->isAllowed());
    $this->addMembership($south, $this->employee, ['lead']);
    self::assertSame(BbWorkspaceAccessCheck::WORKSPACE_MISMATCH_REASON, $this->reason($this->access($this->employee, 'south')));
  }

  /**
   * An account of another project is a 404 and leaves the header empty.
   */
  public function testForeignProjectIs404(): void {
    $other = $this->project->createDuplicate();
    $other->set('key', 'OTHER')->set('name', 'Other')->save();
    self::assertSame([], $this->header('subline', $other));
    $this->expectException(NotFoundHttpException::class);
    $this->page($other);
  }

  /**
   * Time and materials over budget: header, figures, chart, months, panel.
   */
  public function testTimeAndMaterialsOverBudget(): void {
    $this->terms(['hourly_rate' => '110', 'budget_kind' => 'amount', 'budget_value' => '1000']);
    $this->worklog('2026-07-20', ['seconds' => 5 * 3600]);
    $this->worklog('2026-08-03', ['seconds' => 5 * 3600 + 1800]);
    $sheet = $this->sheets()->create($this->account(), '2026-07-01', '2026-07-31', NULL, NULL);
    $this->sheets()->bill($sheet, 'INV-1');

    $header = $this->header('subline');
    self::assertSame(
      ['Budget exceeded by €155', 'Time & materials'],
      array_column(array_column($this->components($header, 'bb_theme:badge'), '#props'), 'label'),
    );
    self::assertSame('started 20 Jul 2026', $this->components($header, 'bb_theme:text')[0]['#props']['text']);
    $crumbs = $this->components($this->header('breadcrumb'), 'bb_theme:breadcrumb')[0]['#props']['items'];
    self::assertSame(['Projects', 'Work', 'Billing accounts'], array_column($crumbs, 'label'));

    $page = $this->page();
    self::assertSame([
      ['Budget', '€1,000', '9.1 h at €110', NULL],
      ['Recorded', '€1,155', '10.5 h at €110', NULL],
      ['Remaining', '−€155', '16% over', 'critical'],
      ['Ready to bill', '€605', '5.5 h not yet billed', NULL],
    ], $this->tiles($page));
    $chart = $this->components($page, 'bb_theme:threshold-chart')[0]['#props'];
    self::assertSame(['value' => 1000, 'label' => 'Budget €1,000'], $chart['limit']);
    self::assertSame('Recorded €1,155', $chart['end_label']);
    // The header says it once.
    self::assertArrayNotHasKey('status', $chart);
    self::assertGreaterThanOrEqual(1155, end($chart['ticks'])['value']);
    self::assertSame('Today', end($chart['dates'])['label']);
    self::assertSame([
      ['August 2026', '5.5 h', '€605', 'Open'],
      ['July 2026', '5.0 h', '€550', 'Billed · ' . $sheet->get('number')->value],
      ['Total', '10.5 h', '€1,155'],
    ], $this->rows($page, 0));
    self::assertSame([['peer', '€1,155 / 10.5 h', '100%']], $this->rows($page, 1));
    self::assertSame([
      'Group' => 'Customer',
      'Project' => 'Work',
      'Type' => 'Time & materials',
      'Hourly rate' => '€110',
      'Budget' => '€1,000',
      'Resets' => 'Never',
      'Default' => 'Yes',
      'External ID' => '—',
      'Ready to bill' => '€605',
      'Billed' => '€550',
      'Last sheet' => $sheet->get('number')->value . ' · Jul',
    ], $this->panel($page));
  }

  /**
   * Unknown money is a dash, and no budget means no message or line.
   */
  public function testWithoutBudgetAndRate(): void {
    $this->worklog('2026-08-03');
    $page = $this->page();
    self::assertSame([
      ['Budget', '—', 'No budget', NULL],
      ['Recorded', '1 h', 'No rate', NULL],
      ['Remaining', '—', 'No budget', NULL],
      ['Ready to bill', '—', '1 h not yet billed', NULL],
    ], $this->tiles($page));
    $chart = $this->components($page, 'bb_theme:threshold-chart')[0]['#props'];
    self::assertArrayNotHasKey('limit', $chart);
    self::assertSame('Recorded 1 h', $chart['end_label']);
    self::assertCount(1, $this->components($this->header('subline'), 'bb_theme:badge'));
    self::assertSame('—', $this->rows($page, 0)[0][2]);
  }

  /**
   * Under a monthly reset the key figures name the current month.
   */
  public function testMonthlyReset(): void {
    $this->terms(['budget_kind' => 'hours', 'budget_value' => '10', 'budget_resets_monthly' => TRUE]);
    $this->worklog('2026-08-03', ['seconds' => 72000]);
    $this->worklog('2026-09-01');
    $page = $this->page();
    self::assertSame(['Budget per month', 'Recorded in September', 'Remaining in September', 'Ready to bill'], array_column($this->tiles($page), 0));
    self::assertSame(['9 h', '90% left'], array_slice($this->tiles($page)[2], 1, 2));
    // August was over its budget; the current month is not.
    self::assertCount(1, $this->components($this->header('subline'), 'bb_theme:badge'));
    self::assertSame('Every month', $this->panel($page)['Resets']);
  }

  /**
   * Non-billable: hours only, no Ready to bill, chart or Billing block.
   */
  public function testNonBillable(): void {
    $this->worklog('2026-08-03', ['seconds' => 7200]);
    $this->terms(['billing_type' => 'non_billable', 'budget_kind' => 'hours', 'budget_value' => '10']);
    $page = $this->page();
    self::assertSame([
      ['Budget', '10 h', 'Hours, never billed', NULL],
      ['Recorded', '2 h', 'No rate', NULL],
      ['Remaining', '8 h', '80% left', NULL],
    ], $this->tiles($page));
    self::assertSame([['August 2026', '2.0 h', '20%'], ['Total', '2.0 h', '20%']], $this->rows($page, 0));
    self::assertSame([], $this->components($page, 'bb_theme:threshold-chart'));
    self::assertArrayNotHasKey('Ready to bill', $this->panel($page));
    self::assertSame(['Time on a non-billable account is never billed and has no rate. The budget is in hours; red marks only an exceeded budget.'], $this->sentences($page));
  }

  /**
   * A monthly fee lists its months newest first, without a release.
   */
  public function testMonthlyFee(): void {
    $this->worklog('2026-08-03', ['seconds' => 7200]);
    $this->worklog('2026-09-01');
    $this->terms([
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '150',
      'hourly_rate' => '100',
      'month_first' => '2026-08',
      'month_last' => '2027-07',
    ]);
    $page = $this->page();
    self::assertSame([
      ['Fee per month', '€150', '12 months · €1,800', NULL],
      ['Recorded in September', '€100', '1 h at €100', NULL],
      ['Remaining in September', '€50', '33% left', NULL],
      ['Ready to bill', '€150', 'August 2026', NULL],
    ], $this->tiles($page));
    self::assertSame([
      ['September 2026 / Current month', '1 Oct 2026', '€150', '€100 / 1.0 h', '€50 / 33% left', 'Running'],
      ['August 2026', '1 Sep 2026', '€150', '€200 / 2.0 h', '−€50 / 33% over', 'Ready to bill'],
      ['Total', '€300', '€300 / 3.0 h', '€0'],
    ], $this->rows($page, 0));
    self::assertSame('September · 1 Oct 2026', $this->panel($page)['Next month']);
    self::assertSame('Aug 2026 – Jul 2027', $this->components($this->header('subline'), 'bb_theme:text')[0]['#props']['text']);
    self::assertCount(1, $this->components($this->header('subline'), 'bb_theme:badge'));
  }

  /**
   * Milestones in order; releasing one stores who and when and follows.
   */
  public function testReleaseOfMilestone(): void {
    $first = $this->milestone('Backend', '2026-10-30');
    $second = $this->milestone('Go-live');
    $this->container->get('bb_track.account_fees')->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'milestones',
      'hourly_rate' => '100',
    ], [['milestone' => $first, 'fee' => '900'], ['milestone' => $second, 'fee' => '100.50']]);
    $page = $this->page();
    self::assertSame(['Ready to bill', '€0', 'No milestone ready to bill', NULL], $this->tiles($page)[3]);
    self::assertSame([
      ['Backend', '30 Oct 2026', '€900', '—', '€900', 'Release'],
      ['Go-live', '—', '€100.50', '—', '€100.50', 'Release'],
      ['Total', '€1,000.50', '—', '€1,000.50'],
    ], $this->rows($page, 0));
    self::assertSame('€900 · Backend', $this->panel($page)['Next to release']);

    $key = 'milestone:' . $first->uuid();
    $this->release($key);
    self::assertSame(['Fee released.'], $this->messages('status'));
    $fee = $this->container->get('bb_track.account_fees')->fees($this->account())[$key];
    self::assertSame(strtotime('2026-08-31 20:00:00 UTC'), $fee['released']);
    self::assertSame((int) $this->employee->id(), $fee['released_by']['uid']);
    $page = $this->page();
    self::assertStringStartsWith('Released ', $this->rows($page, 0)[0][5]);
    self::assertSame('€900', $this->tiles($page)[3][1]);

    // A page loaded before the release: the reason shows, nothing changes.
    $this->release($key);
    self::assertSame(['This fee is already released.'], $this->messages('error'));
    $this->release('milestone:gone');
    self::assertSame(['This billing account changed elsewhere. Reload the page and try again.'], $this->messages('error'));
    self::assertNull($this->container->get('bb_track.account_fees')->fees($this->account())['milestone:' . $second->uuid()]['released']);

    // On a draft it stays ready to bill; billed, neither fee is.
    $this->worklog('2026-08-03');
    $sheet = $this->sheetWithFees('draft', $key);
    $number = $sheet->get('number')->value;
    $page = $this->page();
    self::assertSame(['Ready to bill', '€900', '1 milestone, draft · ' . $number, NULL], $this->tiles($page)[3]);
    self::assertSame('Draft · ' . $number, $this->rows($page, 0)[0][5]);
    $sheet->set('state', 'billed')->save();
    $page = $this->page();
    self::assertSame(['Ready to bill', '€0', 'No milestone ready to bill', NULL], $this->tiles($page)[3]);
    $rows = $this->rows($page, 0);
    self::assertSame('Billed · ' . $number, $rows[0][5]);
    self::assertSame(['No milestone', '€100 / 1.0 h'], $rows[2]);
    self::assertSame('€100.50 · Go-live', $this->panel($page)['Next to release']);
  }

  /**
   * Time recorded before the first fee exceeds no budget: there is none yet.
   */
  public function testNoFeeYetIsNoBudget(): void {
    $this->worklog('2026-08-03', ['seconds' => 6 * 3600]);
    $this->terms(['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones', 'hourly_rate' => '100']);
    $page = $this->page();
    self::assertSame([
      ['Budget', '—', 'No milestones yet', NULL],
      ['Recorded', '€600', '6 h at €100', NULL],
      ['Remaining', '—', 'No budget', NULL],
      ['Ready to bill', '€0', 'No milestone ready to bill', NULL],
    ], $this->tiles($page));
    self::assertArrayNotHasKey('limit', $this->components($page, 'bb_theme:threshold-chart')[0]['#props']);
    self::assertSame([
      ['No milestone', '€600 / 6.0 h'],
      ['Total', '—', '€600 / 6.0 h', '—'],
    ], $this->rows($page, 0));
    self::assertCount(1, $this->components($this->header('subline'), 'bb_theme:badge'));
    // A page loaded while a milestone was still listed.
    $this->release('milestone:gone');
    self::assertSame(['This billing account changed elsewhere. Reload the page and try again.'], $this->messages('error'));

    $this->terms(['fee_kind' => 'monthly', 'fixed_fee' => '150', 'month_first' => '2026-10']);
    $page = $this->page();
    self::assertSame([
      ['Outside the fee months', '€600 / 6.0 h'],
      ['Total', '—', '€600 / 6.0 h', '—'],
    ], $this->rows($page, 0));
    $total = $this->components($page, 'bb_theme:table')[0]['#props']['rows']['total'];
    self::assertSame('strong', $total['cells']['remaining']['emphasis']);
    self::assertCount(1, $this->components($this->header('subline'), 'bb_theme:badge'));
  }

  /**
   * A tiny overrun and a name with markup read as written, escaped once.
   */
  public function testTextIsEscapedOnce(): void {
    $this->container->get('bb_track.account_fees')->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'milestones',
    ], [['milestone' => $this->milestone('R&D <b>'), 'fee' => '900']]);
    $page = $this->page();
    self::assertSame('R&D <b>', $this->rows($page, 0)[0][0]);
    $markup = (string) $this->container->get('renderer')->renderInIsolation($page['#slots']['main']['fees']['#slots']['content']['table']['controls']);
    self::assertStringContainsString('aria-label="Release R&amp;D &lt;b&gt;"', $markup);

    $this->container->get('bb_track.account_fees')->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '1000',
      'hourly_rate' => '1001',
      'month_first' => '2026-09',
    ], NULL);
    $this->worklog('2026-09-01');
    self::assertSame('−€1 / under 1% over', $this->rows($this->page(), 0)[0][4]);
  }

  /**
   * A viewer without the project's update right releases nothing.
   */
  public function testReleaseIsRechecked(): void {
    $this->terms(['billing_type' => 'fixed_fee', 'fixed_fee' => '1000']);
    $this->container->get('current_user')->setAccount($this->peer);
    $this->release('single');
    self::assertSame(['You cannot configure billing accounts for this project.'], $this->messages('error'));
    self::assertTrue($this->account()->get('fee_released')->isEmpty());
  }

  /**
   * A single fee offers Release until its account is archived.
   */
  public function testSingleFeeAndArchivedAccount(): void {
    $this->terms(['billing_type' => 'fixed_fee', 'fixed_fee' => '1000', 'fee_planned' => '2027-01-15']);
    $page = $this->page();
    self::assertSame([['Project fee / Billed once as a whole', '15 Jan 2027', '€1,000', '—', '—', 'Release']], $this->rows($page, 0));
    self::assertSame('Not released', $this->panel($page)['Fee']);
    self::assertCount(1, $this->components($this->header('actions'), 'bb_theme:button'));
    $edit = $this->components($this->header('actions'), 'bb_theme:button')[0]['#props'];
    self::assertStringContainsString(rawurlencode('/accounts/' . $this->accountId), str_replace('/', '%2F', urldecode($edit['href'])));

    $this->account()->set('is_default', FALSE)->set('active', FALSE)->save();
    self::assertSame('Not released', $this->rows($this->page(), 0)[0][5]);
    // No button, but the form: a page loaded earlier still gets its answer.
    $actions = $this->header('actions');
    self::assertSame(['form'], array_keys($actions));
    self::assertTrue($actions['form']['make_default']['#printed']);
    self::assertTrue($actions['form']['archive']['#printed']);
    // A page loaded before the account was archived.
    $this->release('single');
    self::assertSame(['Archived billing accounts cannot be edited.'], $this->messages('error'));
    self::assertTrue($this->account()->get('fee_released')->isEmpty());
  }

  /**
   * Both shipped shell profiles place the header parts.
   */
  public function testShellProfilesPlaceTheHeader(): void {
    foreach (['config/sync', 'recipes/bakers/config'] as $home) {
      $profile = Yaml::parseFile(dirname($this->root) . "/$home/island.profile.bb_shell.yml");
      self::assertContains('bb_track', $profile['dependencies']['module'], $home);
      $slots = $profile['placements']['shell_page_header']['configuration']['component']['slots'];
      foreach (['subline', 'breadcrumb', 'actions'] as $slot) {
        self::assertContains(['source_id' => 'bb_track_account_header', 'source' => ['part' => $slot]], array_map(
          static fn (array $source): array => array_intersect_key($source, ['source_id' => 1, 'source' => 1]),
          $slots[$slot]['sources'],
        ), "$home: $slot");
      }
    }
  }

  /**
   * Sets billing terms on the fixture account.
   *
   * @param array<string, mixed> $values
   *   Field values.
   */
  private function terms(array $values): void {
    $account = $this->account();
    foreach ($values as $name => $value) {
      $account->set($name, $value);
    }
    $account->checkedFees = TRUE;
    $account->save();
  }

  /**
   * The route match of the page, in the fixture project unless given.
   */
  private function match(mixed $project = NULL): RouteMatch {
    $route = $this->container->get('router.route_provider')->getRouteByName(self::ROUTE);
    return new RouteMatch(self::ROUTE, $route, [
      'bb_workspace' => $this->fixtureWorkspace(),
      'bb_project' => $project ?? $this->project,
      'bb_track_account' => $this->account(),
    ], [
      'bb_workspace' => 'week',
      'bb_project' => $this->project->uuid(),
      'bb_track_account' => $this->accountId,
    ]);
  }

  /**
   * The page body.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function page(mixed $project = NULL): array {
    $match = $this->match($project);
    return AccountPageController::create($this->container)->page($match->getParameter('bb_project'), $match->getParameter('bb_track_account'));
  }

  /**
   * One part of the shell's header on the page, without cache metadata.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function header(string $part, mixed $project = NULL): array {
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance('bb_track_account_header', ['settings' => ['part' => $part]]);
    assert($source instanceof AccountHeaderSource);
    (new \ReflectionProperty($source, 'routeMatch'))->setValue($source, $this->match($project));
    $build = $source->getPropValue();
    self::assertContains('route', $build['#cache']['contexts']);
    unset($build['#cache']);
    return $build;
  }

  /**
   * Posts the Release button of a fee to the page.
   */
  private function release(string $key): void {
    $request = Request::create('/', 'POST', [
      'form_id' => 'bb_track_account_release',
      'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('bb_track_account_release')),
      'release:' . $key => 'Release',
    ]);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    try {
      $this->page();
    }
    // The redirect back to the page after a submit.
    catch (EnforcedResponseException) {
    }
    $this->container->get('request_stack')->pop();
  }

  /**
   * The messages of a type, which it clears.
   *
   * @return list<string>
   *   The messages.
   */
  private function messages(string $type): array {
    return array_map('strval', array_values($this->container->get('messenger')->deleteByType($type)));
  }

  /**
   * Label, value, detail and tone of the key figures.
   *
   * @return list<array{string, string, string, ?string}>
   *   The tiles.
   */
  private function tiles(array $page): array {
    return array_map(static fn (array $tile): array => [
      $tile['#props']['label'],
      $tile['#props']['value'],
      $tile['#props']['detail'],
      $tile['#props']['tone'] ?? NULL,
    ], $this->components($page, 'bb_theme:stat-tile'));
  }

  /**
   * The cells of the nth table as text.
   *
   * @return list<list<string>>
   *   The rows.
   */
  private function rows(array $page, int $table): array {
    $props = $this->components($page, 'bb_theme:table')[$table]['#props'];
    return array_map(fn (array $row): array => array_values(array_map(fn (array $cell): string => $this->cell($cell), $row['cells'])), array_values($props['rows']));
  }

  /**
   * A cell as text; a stack joins its lines, a control shows its label.
   */
  private function cell(array $cell): string {
    return match ($cell['kind']) {
      'stack' => implode(' / ', array_map(fn (array $line): string => implode(' ', array_map($this->cell(...), $line)), $cell['lines'])),
      'rendered' => 'Release',
      default => (string) ($cell['value'] ?? $cell['label']),
    };
  }

  /**
   * The panel's values by label.
   *
   * @return array<string, string>
   *   The values.
   */
  private function panel(array $page): array {
    $values = [];
    foreach ($this->components($page, 'bb_theme:list') as $list) {
      foreach ($list['#props']['items'] as $item) {
        $values[$item['cells']['label']['value']] = $item['cells']['value']['value'];
      }
    }
    return $values;
  }

  /**
   * The explaining sentences.
   *
   * @return list<string>
   *   The texts.
   */
  private function sentences(array $page): array {
    return array_column(array_column($this->components($page, 'bb_theme:text'), '#props'), 'text');
  }

  /**
   * A second workspace, South.
   */
  private function south(): BbWorkspaceInterface {
    $south = $this->container->get('entity_type.manager')->getStorage('bb_workspace')->create([
      'name' => 'South',
      'slug' => 'south',
    ]);
    $south->save();
    assert($south instanceof BbWorkspaceInterface);
    return $south;
  }

  /**
   * The access result of the page.
   */
  private function access(UserInterface $user, string $workspace = 'week'): mixed {
    return $this->container->get('access_manager')->checkNamedRoute(self::ROUTE, [
      'bb_workspace' => $workspace,
      'bb_project' => $this->project->uuid(),
      'bb_track_account' => $this->accountId,
    ], $user, TRUE);
  }

  /**
   * The reason of a forbidden result, or ''.
   */
  private function reason(mixed $result): string {
    return $result instanceof AccessResultReasonInterface ? (string) $result->getReason() : '';
  }

  /**
   * Every component render array of one id, depth first.
   *
   * @return list<array<string, mixed>>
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

}
