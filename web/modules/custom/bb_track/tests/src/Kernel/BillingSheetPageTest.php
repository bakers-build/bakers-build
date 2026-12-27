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
use Drupal\Tests\bb_core\Kernel\Statistics\InsightsFixtureTrait;
use Drupal\bb_core\Access\BbWorkspaceAccessCheck;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Controller\BillingSheetController;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Form\BillingSheetActionForm;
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
    $lists = [
      'workspaceList' => ['bb_track.workspace.billing_sheets', []],
      'projectList' => ['bb_track.project.billing_sheets', ['bb_project' => $this->project]],
    ];
    foreach ($lists as $method => [$name, $extra]) {
      $match = $this->match($name, ['bb_workspace' => $this->fixtureWorkspace()] + $extra);
      $build = $this->controller()->$method($match, Request::create('/'));
      $table = $this->components($build, 'bb_theme:table')[0]['#props'];
      self::assertSame(['Number', 'State', 'Account', 'Period', 'Hours', 'Amount', 'Reference'], array_column($table['columns'], 'label'), $method);
      self::assertCount(1, $table['rows']);
      $cells = $table['rows'][0]['cells'];
      self::assertSame($sheet->get('number')->value, $cells['number']['value']);
      self::assertSame('/week/billing-sheets/' . $sheet->uuid(), $cells['number']['url']);
      self::assertSame(['Draft', 'attention'], [(string) $cells['state']['label'], $cells['state']['tone']]);
      $shown = [$cells['hours']['value'], $cells['amount']['value'], $cells['period']['value']];
      self::assertSame(['1:00 h', '80.00 EUR', '2026-08-01 – 2026-08-31'], $shown);
    }
  }

  /**
   * The detail page shows the sheet; its actions follow the state.
   */
  public function testDetailShowsTheSheetAndStateActions(): void {
    $sheet = $this->draft();
    $page = $this->detail($sheet);
    self::assertSame($sheet->get('number')->value, $this->components($page, 'bb_theme:page_header')[0]['#props']['title']);
    $tables = $this->components($page, 'bb_theme:table');
    $values = static fn(array $table, string $key): array => array_column(array_column(array_column($table['#props']['rows'], 'cells'), $key), 'value');
    self::assertContains('Draft', array_map('strval', array_column(array_column(array_column($tables[0]['#props']['rows'], 'cells'), 'value'), 'label')));
    self::assertSame(['Hours', 'People', 'Tickets', 'Rate per hour', 'Amount'], $values($tables[1], 'label'));
    self::assertSame(['1:00 h', '1', '0', '80.00 EUR', '80.00 EUR'], $values($tables[1], 'value'));
    self::assertSame(['2026-08-04'], $values($tables[2], 'date'));
    self::assertSame(['Bill', 'Void'], $this->buttons($page));

    $this->sheets()->bill($sheet, 'INV-1');
    self::assertSame(['Void'], $this->buttons($this->detail($sheet)));
    $this->sheets()->void($sheet);
    self::assertSame([], $this->buttons($this->detail($sheet)));
  }

  /**
   * The detail page lists the fees; a snapshot from before has none.
   */
  public function testDetailShowsFees(): void {
    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), ['billing_type' => 'fixed_fee', 'fixed_fee' => '900'], NULL);
    $fees->release($this->account(), 'single');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL, ['single']);
    $cells = fn(): array => array_map(
      static fn(array $table): array => array_map(static fn(array $row): array => array_column($row['cells'], 'value'), $table['#props']['rows']),
      $this->components($this->detail($sheet), 'bb_theme:table'),
    );
    self::assertContains([['Fixed fee', '900.00 EUR']], $cells());

    $this->sheets()->bill($sheet, 'INV-1');
    $stored = $this->reload($sheet);
    $old = json_decode($stored->get('snapshot')->value, TRUE);
    unset($old['fees']);
    $stored->set('snapshot', json_encode($old))->save();
    self::assertNotContains([['Fixed fee', '900.00 EUR']], $cells());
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
