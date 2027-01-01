<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Access\AccessResultReasonInterface;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Tests\bb_core\Kernel\RailRequestTrait;
use Drupal\Tests\bb_core\Kernel\Statistics\InsightsFixtureTrait;
use Drupal\bb_core\Access\BbWorkspaceAccessCheck;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Controller\BillingSheetController;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Form\BillingSheetActionForm;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The billing sheet lists, the detail page and the Bill and Void forms.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetPageTest extends WorkTimeTestBase {

  use InsightsFixtureTrait;
  use BillingSheetFixtureTrait;
  use RailRequestTrait;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // A real lock, so a second holder can keep the account lock busy.
    $container->register('lock', DatabaseLockBackend::class)->addArgument(new Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['bb_conductor', 'bb_comment', 'bb_thread', 'bb_run', 'bb_term', 'bb_track_billing_sheet'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->container->get('router.builder')->rebuild();
    $this->installInsightsFigures();
    $this->account()->set('hourly_rate', '80.00')->save();
  }

  /**
   * A lead opens the three pages, a member gets 403, a foreign lead 404.
   */
  public function testRouteAccess(): void {
    $sheet = $this->draft();
    $south = $this->south();
    $outsider = $this->createUser([], 'south-lead');
    $this->addMembership($south, $outsider, ['lead']);
    $member = $this->createUser([], 'week-member');
    $this->addMembership($this->fixtureWorkspace(), $member, ['member']);
    $project = $this->project->uuid();
    $routes = [
      'bb_track.workspace.billing_sheets' => [],
      'bb_track.project.billing_sheets' => ['bb_project' => $project],
      'entity.bb_track_billing_sheet.canonical' => ['bb_track_billing_sheet' => $sheet->uuid()],
      'bb_track.billing_sheet.bill' => ['bb_track_billing_sheet' => $sheet->uuid()],
      'bb_track.billing_sheet.void' => ['bb_track_billing_sheet' => $sheet->uuid()],
    ];
    foreach ($routes as $name => $parameters) {
      self::assertTrue($this->access($name, $parameters, $this->employee)->isAllowed(), "$name: lead");
      $denied = $this->access($name, $parameters, $member);
      self::assertFalse($denied->isAllowed(), "$name: member");
      self::assertNotSame(BbWorkspaceAccessCheck::WORKSPACE_MISMATCH_REASON, $this->reason($denied), "$name: member gets 403");
      $foreign = $this->access($name, $parameters, $outsider);
      self::assertSame(BbWorkspaceAccessCheck::WORKSPACE_MISMATCH_REASON, $this->reason($foreign), "$name: foreign lead gets 404");
    }
    self::assertSame('/week/billing-sheets/' . $sheet->uuid(), $sheet->toUrl('canonical')->toString());
  }

  /**
   * A sheet of another workspace is a 404 on the detail page and the form.
   */
  public function testForeignSheetAndProjectAre404(): void {
    $sheet = $this->draft();
    $south = $this->south();
    $route = $this->container->get('router.route_provider')->getRouteByName('entity.bb_track_billing_sheet.canonical');
    $match = new RouteMatch('entity.bb_track_billing_sheet.canonical', $route, [
      'bb_workspace' => $south,
      'bb_track_billing_sheet' => $sheet,
    ]);
    try {
      $this->controller()->detail($match, Request::create('/'));
      self::fail('Expected a 404.');
    }
    catch (NotFoundHttpException) {
    }
    $project = $this->match('bb_track.project.billing_sheets', [
      'bb_workspace' => $south,
      'bb_project' => $this->project,
    ]);
    try {
      $this->controller()->projectList($project, Request::create('/'));
      self::fail('Expected a 404.');
    }
    catch (NotFoundHttpException) {
    }
    $this->expectException(NotFoundHttpException::class);
    $this->container->get('form_builder')->getForm(BillingSheetActionForm::class, $south, $sheet, 'void');
  }

  /**
   * The workspace and project lists show one row per sheet in the columns.
   */
  public function testListsRenderRows(): void {
    $sheet = $this->draft();
    foreach (['workspace' => FALSE, 'project' => TRUE] as $name => $project) {
      $page = $this->listPage([], $project);
      $table = $this->components($page, 'bb_theme:table')[0]['#props'];
      self::assertSame(['Number', 'State', 'Account', 'Period', 'Hours', 'Amount', 'Reference'], array_column($table['columns'], 'label'), $name);
      self::assertCount(1, $table['rows']);
      $cells = $table['rows'][0]['cells'];
      self::assertSame('/week/billing-sheets/' . $sheet->uuid(), $cells['number']['url']);
      self::assertSame([
        $sheet->get('number')->value,
        'Draft',
        'Project work, Time & materials',
        'August 2026',
        "1.0\u{a0}h",
        '€80',
        '—',
      ], $this->rows($page)[0]);
      self::assertArrayNotHasKey('emphasis', $table['rows'][0]);
    }
  }

  /**
   * State, account and year combine; unknown and foreign values are ignored.
   */
  public function testListFiltersCombineAndIgnoreForeignValues(): void {
    $draft = $this->draft();
    $other = $this->otherAccount();
    $this->worklog('2026-08-04', ['account_id' => $other->id()]);
    $billed = $this->sheets()->bill($this->sheets()->create($other, '2026-08-01', '2026-08-31', NULL, NULL), 'INV-2');
    $old = $this->draft();
    $old->set('number', 'BS-2020-0001')->save();
    $numbers = fn(array $query): array => array_column($this->rows($this->listPage($query)), 0);
    [$first, $second] = [$draft->get('number')->value, $billed->get('number')->value];

    self::assertSame([$second, $first], $numbers([]), 'The current year is the default.');
    self::assertSame([$first], $numbers(['state' => 'draft']));
    self::assertSame([], $numbers(['state' => 'draft', 'filter' => ['account' => [$other->uuid()]]]));
    self::assertSame([$second], $numbers(['state' => 'billed', 'filter' => ['account' => [$other->uuid()]]]));
    self::assertSame(['BS-2020-0001'], $numbers(['filter' => ['year' => ['2020']]]));
    foreach ([
      ['state' => 'nonsense'],
      ['state' => ['draft']],
      ['filter' => ['account' => ['nonsense']]],
      ['filter' => ['account' => 'x', 'year' => 'y']],
      ['filter' => 'x'],
      ['filter' => ['year' => ['1066']]],
      ['page' => 'x'],
      ['page' => '99'],
      ['page' => '-1'],
      ['page' => (string) PHP_INT_MAX],
    ] as $query) {
      self::assertSame([$second, $first], $numbers($query), (string) json_encode($query));
    }
    $foreign = $this->foreignAccount();
    self::assertSame([$second, $first], $numbers(['filter' => ['account' => [$foreign->uuid()]]]));
    self::assertNotContains((string) $foreign->label(), $this->options($this->listPage([]), 'account'));
    self::assertSame(['All accounts', 'No rate yet', 'Project work'], $this->options($this->listPage([]), 'account'));
    self::assertSame([gmdate('Y'), '2020'], $this->options($this->listPage([]), 'year'));
  }

  /**
   * Links keep the other filters; paging keeps all, a new state drops it.
   */
  public function testListLinksKeepTheFilters(): void {
    for ($day = 1; $day <= 51; $day++) {
      $this->sheetOfNumber($day);
    }
    $filter = ['account' => [$this->account()->uuid()]];
    $page = $this->listPage(['state' => 'draft', 'filter' => $filter, 'page' => '1']);
    self::assertCount(1, $this->rows($page));
    $states = [];
    foreach ($this->components($page, 'bb_theme:segmented_control')[0]['#props']['items'] as $item) {
      parse_str((string) parse_url($item['url'], PHP_URL_QUERY), $query);
      self::assertArrayNotHasKey('page', $query);
      self::assertSame($filter['account'], ((array) $query['filter'])['account']);
      $states[$item['label']] = [$query['state'] ?? NULL, $item['active']];
    }
    self::assertSame([
      'All' => [NULL, FALSE],
      'Draft' => ['draft', TRUE],
      'Billed' => ['billed', FALSE],
      'Voided' => ['voided', FALSE],
    ], $states);
    $links = array_column(array_column($this->components($page, 'bb_theme:button'), '#props'), 'href', 'label');
    parse_str((string) parse_url($links['Previous'], PHP_URL_QUERY), $query);
    self::assertSame(['draft', $filter['account']], [$query['state'], ((array) $query['filter'])['account']]);
    self::assertArrayNotHasKey('Next', $links);
  }

  /**
   * The figures follow the account, not the state, and name what is unknown.
   */
  public function testListFigures(): void {
    $this->draft();
    $other = $this->otherAccount();
    $this->worklog('2026-08-04', ['account_id' => $other->id()]);
    $this->sheets()->create($other, '2026-08-01', '2026-08-31', NULL, NULL);
    $figures = fn(array $query): array => $this->figures($this->listPage($query));
    $expected = [
      ['Draft', '€80', '2 sheets · without No rate yet, which has no rate'],
      ['Billed in ' . gmdate('Y'), '€0', '0 sheets'],
      ['Ready to bill', '€80', 'without No rate yet, which has no rate · see Budgets'],
    ];
    self::assertSame($expected, $figures([]));
    self::assertSame($expected, $figures(['state' => 'voided']));
    self::assertSame([
      ['Draft', '€80', '1 sheet · Project work'],
      ['Billed in ' . gmdate('Y'), '€0', '0 sheets'],
      ['Ready to bill', '€80', 'see Budgets'],
    ], $figures(['filter' => ['account' => [$this->account()->uuid()]]]));
    self::assertSame('—', $figures(['filter' => ['account' => [$other->uuid()]]])[0][1]);
    $page = $this->listPage([]);
    self::assertStringEndsWith('/insights/budgets', $this->components($page, 'bb_theme:stat-tile')[2]['#props']['url']);
    self::assertStringContainsString('created from an account in Budgets', $this->texts($page));
  }

  /**
   * No match says which filters found nothing.
   */
  public function testListExplainsEmptyResult(): void {
    $this->draft();
    $page = $this->listPage(['state' => 'voided', 'filter' => ['account' => [$this->account()->uuid()]]]);
    self::assertSame([], $this->components($page, 'bb_theme:table'));
    $message = $this->components($page, 'bb_theme:empty-state')[0]['#props']['message'];
    foreach (['voided', 'Project work', gmdate('Y')] as $part) {
      self::assertStringContainsString($part, $message);
    }
    self::assertStringContainsString('created from an account in Budgets', $this->texts($page));
  }

  /**
   * A filter looks active only when it differs from the default.
   */
  public function testListMarksOnlyChosenFilters(): void {
    $this->draft()->set('number', 'BS-2020-0001')->save();
    $active = function (array $filter): array {
      $props = array_column($this->components($this->listPage(['filter' => $filter]), 'bb_theme:option_picker'), '#props');
      return array_column($props, 'prominent', 'label');
    };
    self::assertSame(['Account' => FALSE, 'Year' => FALSE], $active([]));
    self::assertSame(['Account' => FALSE, 'Year' => FALSE], $active(['year' => [gmdate('Y')]]));
    self::assertSame(['Account' => FALSE, 'Year' => TRUE], $active(['year' => ['2020']]));
    self::assertSame(['Account' => TRUE, 'Year' => FALSE], $active(['account' => [$this->account()->uuid()]]));
  }

  /**
   * An account's name reaches the page as written, not escaped twice.
   */
  public function testListWritesAccountNamesAsTheyAre(): void {
    $name = "Bread & 'Butter' <Co>";
    $this->account()->set('name', $name)->set('hourly_rate', NULL)->save();
    $this->draft();
    $page = $this->listPage(['state' => 'voided', 'filter' => ['account' => [$this->account()->uuid()]]]);
    self::assertStringContainsString("without $name, which", $this->figures($page)[0][2]);
    self::assertStringContainsString("for $name in", $this->components($page, 'bb_theme:empty-state')[0]['#props']['message']);
  }

  /**
   * A voided sheet is muted, a sheet with fees names them as its period.
   */
  public function testListShowsVoidedAndFeeSheets(): void {
    $this->sheets()->void($this->draft());
    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '4500.50',
      'month_first' => '2026-01',
    ], NULL);
    $this->sheets()->create($this->account(), '2026-01-01', '2026-02-28', NULL, NULL, ['month:2026-01', 'month:2026-02']);
    $page = $this->listPage([]);
    $rows = $this->rows($page);
    self::assertSame('Project work, Fixed fee · Monthly', $rows[0][2]);
    self::assertSame(['January 2026, February 2026', '€9,001'], [$rows[0][3], $rows[0][5]]);
    self::assertSame(['Voided', '€80'], [$rows[1][1], $rows[1][5]]);
    self::assertSame([NULL, 'muted'], array_map(static fn(array $row): ?string => $row['emphasis'] ?? NULL, $this->components($page, 'bb_theme:table')[0]['#props']['rows']));
  }

  /**
   * The sheet page: state, actions with their effect, figures, tickets.
   */
  public function testDetailShowsTheSheetAndStateActions(): void {
    $this->account()->set('external_id', 'EXT-7')->save();
    $ticket = $this->ticket('Design');
    $this->worklog('2026-08-03', ['seconds' => 1800, 'ticket_id' => $ticket->id()]);
    $this->worklog('2026-08-05', ['seconds' => 3600, 'ticket_id' => $ticket->id(), 'owner' => $this->employee->id()]);
    $sheet = $this->draft();
    $page = $this->detail($sheet);
    self::assertSame(['Bill', 'Void'], $this->buttons($page));
    self::assertStringContainsString('Billing locks the 3 worklogs of this sheet. Voiding frees them again.', $this->texts($page));
    self::assertSame([
      ['Hours', "2.5\u{a0}h", '3 worklogs'],
      ['People', '2', 'employee, peer'],
      ['Tickets', '1', "and 1.0\u{a0}h without ticket"],
      ['Amount', '€200', "2.5\u{a0}h × €80"],
    ], $this->figures($page));
    self::assertSame([
      [$ticket->getIdentifier() . ', Design', 'E, P', "1.5\u{a0}h", '€120'],
      ['No ticket', 'P', "1.0\u{a0}h", '€80'],
      ['Total', '2 people', "2.5\u{a0}h", '€200'],
    ], $this->rows($page));
    self::assertSame([
      'Account' => 'Project work, Time & materials',
      'Account ID' => 'EXT-7',
      'Project' => 'Work',
      'Period' => 'August 2026',
      'Rate' => '€80 / h',
      'Reference' => '—',
      'Note' => '—',
      'Created' => $this->container->get('bb_core.date')->date((int) $sheet->get('created')->value) . ', employee',
      'Billed' => '—',
    ], $this->properties($page));

    $this->sheets()->bill($sheet, 'INV-1');
    $page = $this->detail($sheet);
    self::assertSame(['Void'], $this->buttons($page));
    self::assertStringContainsString('Voiding frees the 3 worklogs of this sheet.', $this->texts($page));
    self::assertSame('INV-1', $this->properties($page)['Reference']);
    $this->sheets()->void($sheet);
    $page = $this->detail($sheet);
    self::assertSame([], $this->buttons($page));
    self::assertSame('€200', $this->figures($page)[3][1]);
  }

  /**
   * One worklog reads in the singular.
   */
  public function testDetailOfOneWorklog(): void {
    $page = $this->detail($this->draft());
    self::assertStringContainsString('Billing locks the 1 worklog of this sheet. Voiding frees it again.', $this->texts($page));
    self::assertSame(['1.0' . "\u{a0}h", '1 worklog'], array_slice($this->figures($page)[0], 1));
    self::assertSame('1 person', $this->rows($page)[1][1]);
  }

  /**
   * A draft that lost its worklogs and has no fees claims neither.
   */
  public function testDetailOfAnEmptiedDraft(): void {
    $worklog = $this->worklog('2026-08-04');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $this->sheets()->update($sheet, [], [$worklog->uuid()], NULL);
    $texts = $this->texts($this->detail($sheet));
    self::assertStringContainsString('This sheet holds no worklogs and no fees, so it cannot be billed.', $texts);
    self::assertStringNotContainsString('the fees of this sheet', $texts);
  }

  /**
   * A fixed-fee draft without a fee says that Bill needs one.
   */
  public function testDetailOfFixedFeeDraftWithoutFee(): void {
    $sheet = $this->draft();
    $this->account()->set('billing_type', 'fixed_fee')->set('hourly_rate', NULL)->set('fixed_fee', '900')->save();
    $texts = $this->texts($this->detail($sheet));
    self::assertStringContainsString('This fixed-fee sheet needs a fee before it can be billed. Voiding frees its 1 worklog again.', $texts);
    self::assertStringNotContainsString('Billing locks', $texts);
  }

  /**
   * Ticket amounts add up to the sheet's amount to the cent.
   */
  public function testTicketAmountsAddUp(): void {
    $this->account()->set('hourly_rate', '100.00')->save();
    // Three times 20 minutes: 33.33 each, 100.00 in all.
    foreach (['One', 'Two', 'Three'] as $title) {
      $this->worklog('2026-08-03', ['seconds' => 1200, 'ticket_id' => $this->ticket($title)->id()]);
    }
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $amounts = array_column($this->rows($this->detail($sheet)), 3);
    self::assertSame('€100', array_pop($amounts));
    $cents = array_map(static fn(string $amount): int => (int) round((float) substr($amount, strlen('€')) * 100), $amounts);
    self::assertSame(10000, array_sum($cents));
    self::assertCount(3, $cents);
    foreach ($cents as $share) {
      self::assertEqualsWithDelta(3333, $share, 1);
    }
  }

  /**
   * Without a rate the amounts are unknown, not 0.
   */
  public function testDetailWithoutRate(): void {
    $this->account()->set('hourly_rate', NULL)->save();
    $page = $this->detail($this->draft());
    self::assertSame(['Amount', '—', 'The account has no hourly rate'], $this->figures($page)[3]);
    self::assertSame(['—', '—'], array_column($this->rows($page), 3));
    self::assertSame('—', $this->properties($page)['Rate']);
  }

  /**
   * A fixed fee: time has no amount, the fees are listed and make the total.
   */
  public function testDetailShowsFees(): void {
    $this->worklog('2026-08-04');
    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '900'], NULL);
    $fees->release($this->account(), 'single');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL, ['single']);
    $expected = [
      ['No ticket', 'P', "1.0\u{a0}h", '—'],
      ['Fixed fee', '', '', '€900'],
      ['Total', '1 person', "1.0\u{a0}h", '€900'],
    ];
    $page = $this->detail($sheet);
    self::assertSame($expected, $this->rows($page));
    self::assertSame(['Amount', '€900', 'Fixed fee'], $this->figures($page)[3]);
    // The account's type shares the value's cell, so it never wraps under the
    // label.
    $account = $this->components($page, 'bb_theme:list')[0]['#props']['items'][0]['cells'];
    self::assertSame(['label', 'value'], array_keys($account));

    $this->sheets()->bill($sheet, 'INV-1');
    self::assertSame($expected, $this->rows($this->detail($sheet)));
    // A snapshot from before fees existed.
    $stored = $this->reload($sheet);
    $old = json_decode($stored->get('snapshot')->value, TRUE);
    unset($old['fees']);
    $stored->set('snapshot', json_encode($old))->save();
    self::assertSame([$expected[0], $expected[2]], $this->rows($this->detail($sheet)));
  }

  /**
   * The sidebar marks Insights as current on the list and on a sheet.
   */
  public function testInsightsIsCurrentInTheSidebar(): void {
    $sheet = $this->draft();
    $this->setCurrentUser($this->employee);
    $routes = [
      'bb_track.workspace.billing_sheets' => [],
      'entity.bb_track_billing_sheet.canonical' => ['bb_track_billing_sheet' => $sheet->uuid()],
    ];
    $this->enableModules(['ui_patterns']);
    foreach ($routes as $route => $parameters) {
      $this->visit($route, ['bb_workspace' => 'week'] + $parameters);
      $current = array_filter($this->sourceValue('bb_menu', 'links', ['menu' => 'bakers-rail']), static fn(array $item): bool => $item['in_active_trail'] ?? FALSE);
      self::assertSame(['Insights'], array_values(array_column($current, 'title')), $route);
    }
  }

  /**
   * The shell header is filled on a sheet of its own workspace only.
   */
  public function testShellHeaderOnlyOnTheSheetsPage(): void {
    $sheet = $this->draft();
    $this->south();
    $this->enableModules(['ui_patterns']);
    $this->setCurrentUser($this->employee);
    $header = fn(string $part): array => $this->sourceValue('bb_track_billing_sheet_header', 'slot', ['part' => $part]);

    $route = 'entity.bb_track_billing_sheet.canonical';
    $parameters = ['bb_track_billing_sheet' => $sheet->uuid()];
    $this->visit($route, ['bb_workspace' => 'week'] + $parameters);
    self::assertSame('Project work · August 2026', $header('subline')['#plain_text']);
    self::assertSame('bb_theme:breadcrumb', $header('breadcrumb')['#component']);

    foreach ([
      [$route, ['bb_workspace' => 'south'] + $parameters],
      ['bb_track.workspace.billing_sheets', ['bb_workspace' => 'week']],
    ] as [$other, $elsewhere]) {
      $this->visit($other, $elsewhere);
      foreach (['subline', 'breadcrumb'] as $part) {
        self::assertSame(['#cache'], array_keys($header($part)), "$other: $part");
      }
    }
  }

  /**
   * The shell header names the sheet, its place, account and period.
   */
  public function testShellHeaderNamesTheSheet(): void {
    $sheet = $this->draft();
    self::assertSame($sheet->get('number')->value, (string) BillingSheetController::title($sheet));
    $match = $this->match('entity.bb_track_billing_sheet.canonical', [
      'bb_workspace' => $this->fixtureWorkspace(),
      'bb_track_billing_sheet' => $sheet,
    ]);
    self::assertSame('Project work · August 2026', $this->container->get('bb_track.billing_sheet_detail_page')->subline($sheet));
    $crumbs = $this->container->get('bb_track.billing_sheet_detail_page')->breadcrumb($match->getParameter('bb_workspace'));
    self::assertSame([
      ['label' => 'Insights', 'url' => '/week/insights'],
      ['label' => 'Billing sheets', 'url' => '/week/insights/billing-sheets'],
    ], $crumbs['#props']['items']);
  }

  /**
   * Bill takes the reference, Void confirms; both change the state.
   */
  public function testBillAndVoidForms(): void {
    $sheet = $this->draft();
    $form = $this->container->get('form_builder')->getForm(BillingSheetActionForm::class, $this->fixtureWorkspace(), $this->reload($sheet), 'bill');
    self::assertArrayHasKey('reference', $form);
    self::assertNotFalse($form['actions']['submit']['#access']);

    $state = $this->submit($sheet, 'bill', 'INV-9');
    self::assertSame('billed', $this->reload($sheet)->get('state')->value);
    self::assertSame('INV-9', $this->reload($sheet)->get('external_reference')->value);
    self::assertFalse($state->hasAnyErrors());

    $form = $this->container->get('form_builder')->getForm(BillingSheetActionForm::class, $this->fixtureWorkspace(), $this->reload($sheet), 'bill');
    self::assertFalse($form['actions']['submit']['#access'], 'Bill is hidden unless draft.');
    $this->submit($sheet, 'void');
    self::assertSame('voided', $this->reload($sheet)->get('state')->value);
    $form = $this->container->get('form_builder')->getForm(BillingSheetActionForm::class, $this->fixtureWorkspace(), $this->reload($sheet), 'void');
    self::assertFalse($form['actions']['submit']['#access'], 'Void is hidden when voided.');
  }

  /**
   * The Bill and Void forms build on a dialog request (the form id is valid).
   */
  public function testActionFormBuildsOnDialogRequest(): void {
    $sheet = $this->draft();
    $request = Request::create('/', 'GET', ['_wrapper_format' => 'island_dialog']);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    foreach (['bill', 'void'] as $action) {
      $form = $this->container->get('form_builder')->getForm(BillingSheetActionForm::class, $this->fixtureWorkspace(), $this->reload($sheet), $action);
      self::assertNotEmpty($form['#after_build']);
    }
  }

  /**
   * A refusal shows as an error and a member's submit changes nothing.
   */
  public function testRefusalsShowAsErrorsAndMembersAreRechecked(): void {
    $sheet = $this->draft();
    $this->submit($sheet, 'bill', '   ');
    self::assertSame('draft', $this->reload($sheet)->get('state')->value);
    self::assertNotEmpty($this->container->get('messenger')->messagesByType('error'));
    $this->container->get('messenger')->deleteAll();

    $member = $this->createUser([], 'week-member');
    $this->addMembership($this->fixtureWorkspace(), $member, ['member']);
    $this->container->get('current_user')->setAccount($member);
    $this->submit($sheet, 'bill', 'INV-1');
    self::assertSame('draft', $this->reload($sheet)->get('state')->value);
    self::assertNotEmpty($this->container->get('messenger')->messagesByType('error'));
  }

  /**
   * A busy account lock shows as an error and leaves the sheet as it was.
   */
  public function testLockContentionShowsAsAnError(): void {
    $sheet = $this->draft();
    $release = $this->holdLockAsAnotherRequest('bb_track:account:' . $this->accountId);
    try {
      $this->submit($sheet, 'bill', 'INV-1');
      $this->submit($sheet, 'void');
    }
    finally {
      $release();
    }
    self::assertSame('draft', $this->reload($sheet)->get('state')->value);
    $errors = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    self::assertSame(['Time data is being changed. Refresh and retry.'], array_values(array_unique($errors)));
  }

  /**
   * A database error is not shown to the lead; it propagates to be logged.
   */
  public function testDatabaseErrorIsNotShownToTheLead(): void {
    $sheet = $this->draft();
    $this->container->get('database')->schema()->dropTable('bb_track_worklog');
    try {
      $this->submit($sheet, 'bill', 'INV-1');
      self::fail('The database error was swallowed.');
    }
    catch (DatabaseExceptionWrapper) {
    }
    self::assertSame([], $this->container->get('messenger')->messagesByType('error'));
  }

  /**
   * A draft sheet of one hour of the peer on the fixture account.
   */
  private function draft(): BillingSheet {
    $this->worklog('2026-08-04');
    return $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
  }

  /**
   * Submits the action form.
   */
  private function submit(BillingSheet $sheet, string $action, string $reference = ''): FormStateInterface {
    $state = new FormState();
    $state->setValues(['reference' => $reference]);
    $this->container->get('form_builder')->submitForm(BillingSheetActionForm::class, $state, $this->fixtureWorkspace(), $this->reload($sheet), $action);
    return $state;
  }

  /**
   * The sheet freshly loaded.
   */
  private function reload(BillingSheet $sheet): BillingSheet {
    $this->container->get('entity_type.manager')->getStorage('bb_track_billing_sheet')->resetCache([$sheet->id()]);
    return BillingSheet::load($sheet->id());
  }

  /**
   * The detail page body.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function detail(BillingSheet $sheet): array {
    $match = $this->match('entity.bb_track_billing_sheet.canonical', [
      'bb_workspace' => $this->fixtureWorkspace(),
      'bb_track_billing_sheet' => $this->reload($sheet),
    ]);
    return $this->controller()->detail($match, Request::create('/'));
  }

  /**
   * The list page of the workspace, or of the fixture project.
   *
   * @param array<string, mixed> $query
   *   The query.
   * @param bool $project
   *   Whether to build the project's list.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function listPage(array $query, bool $project = FALSE): array {
    $workspace = ['bb_workspace' => $this->fixtureWorkspace()];
    $request = Request::create('/', 'GET', $query);
    return $project
      ? $this->controller()->projectList($this->match('bb_track.project.billing_sheets', $workspace + ['bb_project' => $this->project]), $request)
      : $this->controller()->workspaceList($this->match('bb_track.workspace.billing_sheets', $workspace), $request);
  }

  /**
   * The first table's rows as text, a stack's parts joined.
   *
   * @param array<string, mixed> $page
   *   The page.
   *
   * @return list<list<string>>
   *   The rows; none without a table.
   */
  private function rows(array $page): array {
    $table = $this->components($page, 'bb_theme:table')[0]['#props'] ?? ['columns' => [], 'rows' => []];
    $rows = [];
    foreach ($table['rows'] as $row) {
      $rows[] = array_map(
        static fn(string $key): string => self::cellText($row['cells'][$key] ?? []),
        array_values(array_column($table['columns'], 'key')),
      );
    }
    return $rows;
  }

  /**
   * A cell as text, a stack's parts joined.
   *
   * @param array<string, mixed> $cell
   *   The cell.
   */
  private static function cellText(array $cell): string {
    return implode(', ', array_map(
      static fn(array $part): string => (string) ($part['value'] ?? $part['label'] ?? ''),
      ($cell['kind'] ?? '') === 'stack' ? array_merge(...$cell['lines']) : [$cell],
    ));
  }

  /**
   * Label, value and detail of every figure.
   *
   * @param array<string, mixed> $page
   *   The page.
   *
   * @return list<list<string>>
   *   The figures.
   */
  private function figures(array $page): array {
    $figures = [];
    foreach ($this->components($page, 'bb_theme:stat-tile') as $tile) {
      $props = $tile['#props'];
      $figures[] = [$props['label'], $props['value'], $props['detail'] ?? ''];
    }
    return $figures;
  }

  /**
   * The properties, their values joined.
   *
   * @param array<string, mixed> $page
   *   The page.
   *
   * @return array<string, string>
   *   Values by label.
   */
  private function properties(array $page): array {
    $properties = [];
    foreach ($this->components($page, 'bb_theme:list')[0]['#props']['items'] as $item) {
      $cells = $item['cells'];
      $label = $cells['label']['value'];
      unset($cells['label']);
      $properties[$label] = implode(', ', array_map(self::cellText(...), $cells));
    }
    return $properties;
  }

  /**
   * Every zone description of the page.
   *
   * @param array<string, mixed> $page
   *   The page.
   */
  private function texts(array $page): string {
    return implode(' ', array_column(array_column($this->components($page, 'bb_theme:zone'), '#props'), 'description')) . json_encode($page, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
  }

  /**
   * The labels a filter offers.
   *
   * @param array<string, mixed> $page
   *   The page.
   * @param string $key
   *   The filter.
   *
   * @return list<string>
   *   The labels.
   */
  private function options(array $page, string $key): array {
    foreach ($this->components($page, 'bb_theme:option_list') as $list) {
      if ($list['#props']['input_name'] === 'filter[' . $key . '][]') {
        return array_map('strval', array_column($list['#props']['options'], 'label'));
      }
    }
    return [];
  }

  /**
   * A second account of the fixture project, without a rate.
   */
  private function otherAccount(): Account {
    $account = Account::create([
      'name' => 'No rate yet',
      'project_id' => $this->project->id(),
      'billing_type' => 'time_material',
    ]);
    assert($account instanceof Account);
    $account->save();
    return $account;
  }

  /**
   * An account of a project in another workspace.
   */
  private function foreignAccount(): Account {
    $types = $this->container->get('entity_type.manager');
    $group = $types->getStorage('bb_group')->create(['name' => 'South group', 'workspace_id' => $this->south()->id()]);
    $group->save();
    $project = $types->getStorage('bb_project')->create([
      'name' => 'Foreign',
      'key' => 'FOR',
      'group_id' => $group->id(),
    ]);
    $project->save();
    $account = Account::create([
      'name' => 'Foreign account',
      'project_id' => $project->id(),
      'billing_type' => 'time_material',
    ]);
    assert($account instanceof Account);
    $account->save();
    return $account;
  }

  /**
   * A stored draft of the current year with this sequence number.
   */
  private function sheetOfNumber(int $sequence): void {
    BillingSheet::create([
      'workspace_id' => $this->fixtureWorkspace()->id(),
      'account_id' => $this->accountId,
      'number' => sprintf('BS-%s-%04d', gmdate('Y'), $sequence),
      'sequence' => $sequence,
      'period_from' => '2026-08-01',
      'period_to' => '2026-08-31',
      'owner_user_id' => $this->employee->id(),
    ])->save();
  }

  /**
   * A ticket of the fixture project.
   */
  private function ticket(string $title): BbTicketInterface {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => $title,
      'project_id' => $this->project->id(),
      'workflow' => 'bb_work',
    ]);
    assert($ticket instanceof BbTicketInterface);
    $ticket->save();
    return $ticket;
  }

  /**
   * The action button labels of a detail page.
   *
   * @param array<string, mixed> $page
   *   The page.
   *
   * @return list<string>
   *   The labels.
   */
  private function buttons(array $page): array {
    return array_column(array_column($this->components($page, 'bb_theme:button'), '#props'), 'label');
  }

  /**
   * A second workspace, South.
   */
  private function south(): BbWorkspaceInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_workspace');
    $south = $storage->create(['name' => 'South', 'slug' => 'south']);
    $south->save();
    assert($south instanceof BbWorkspaceInterface);
    return $south;
  }

  /**
   * A route match of a named route with parameters.
   *
   * @param string $name
   *   The route name.
   * @param array<string, mixed> $parameters
   *   The upcast parameters.
   */
  private function match(string $name, array $parameters): RouteMatch {
    $route = $this->container->get('router.route_provider')->getRouteByName($name);
    return new RouteMatch($name, $route, $parameters);
  }

  /**
   * What a UI Patterns source gives on the current request.
   *
   * @param string $id
   *   The source.
   * @param string $prop_type
   *   The prop type it fills.
   * @param array<string, string> $settings
   *   Its settings.
   *
   * @return array<mixed>
   *   The value.
   */
  private function sourceValue(string $id, string $prop_type, array $settings): array {
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition($prop_type)['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')
      ->createInstance($id, SourcePluginBase::buildConfiguration('value', $definition, ['source' => $settings], []));
    assert($source instanceof SourcePluginBase);
    return $source->getPropValue();
  }

  /**
   * The controller.
   */
  private function controller(): BillingSheetController {
    $this->setCurrentUser($this->employee);
    return BillingSheetController::create($this->container);
  }

  /**
   * The access result of a named route in the fixture workspace.
   *
   * @param string $name
   *   The route name.
   * @param array<string, string> $parameters
   *   Further route parameters.
   * @param \Drupal\user\UserInterface $account
   *   The visitor.
   */
  private function access(string $name, array $parameters, UserInterface $account): mixed {
    return $this->container->get('access_manager')->checkNamedRoute($name, ['bb_workspace' => 'week'] + $parameters, $account, TRUE);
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

}
