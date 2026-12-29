<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\EnforcedResponseException;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Form\AccountEditForm;
use Drupal\bb_track\Form\AccountForm;
use Drupal\bb_track\WorkAssignments;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The project's billing face and its New / Edit dialog.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountFormTest extends WorkTimeTestBase {

  use FeeFixtureTrait;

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
    $this->installFees();
    // A rebuilt form is cached with the project.
    $this->installEntitySchema('bb_environment');
    $this->container->get('current_user')->setAccount($this->employee);
  }

  /**
   * Rows offer exactly the actions the default/link rules allow.
   */
  public function testRowsOfferOnlyAllowedActions(): void {
    $unlinked = $this->assignments()->saveAccount(
      $this->projectId(),
      ['name' => 'Unlinked', 'external_id' => 'HARV-1'],
    );
    $linked = $this->assignments()->saveAccount(
      $this->projectId(),
      ['name' => 'Linked'],
    );
    $ticket = $this->ticket('Linked ticket');
    $this->assignments()->linkTicket((int) $ticket->id(), (int) $linked->id(), 0);

    $form = $this->buildForm();
    $controls = $form['controls'];
    self::assertSame(['edit'], Element::children($controls[$this->accountId]));
    self::assertSame(['edit', 'make_default', 'archive'], Element::children($controls[(int) $unlinked->id()]));
    self::assertSame(['edit', 'archive'], Element::children($controls[(int) $linked->id()]));
    // The default leads the list; a row names the tickets it links.
    $items = $form['#bb_zone']['items'];
    self::assertSame('Project work', $items[0]['cells']['name']['value']);
    self::assertSame('Default', $items[0]['cells']['default']['label']);
    self::assertSame('Linked', $items[1]['cells']['name']['value']);
    self::assertStringStartsWith('Linked to ', $items[1]['cells']['tickets']['value']);
    // An account has no page: the name opens nothing, Edit returns to the list.
    self::assertArrayNotHasKey('url', $items[1]['cells']['name']);
    self::assertFalse($this->container->get('entity_type.manager')->getDefinition('bb_track_account')->hasLinkTemplate('canonical'));
    $list = Url::fromRoute('bb_track.account', ['bb_project' => $this->project->uuid()])->toString();
    self::assertStringEndsWith('?destination=' . $list, $controls[(int) $linked->id()]['edit']['#props']['href']);
  }

  /**
   * Make default moves the flag to the pressed row's account.
   */
  public function testMakeDefault(): void {
    $next = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Next']);
    $this->press('make_default', (int) $next->id(), 'Make default');
    self::assertSame((int) $next->id(), (int) $this->assignments()->defaultAccount($this->projectId())->id());
  }

  /**
   * Archive keeps the row readable among the archived accounts.
   */
  public function testArchiveKeepsTheRow(): void {
    $other = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Pilot', 'external_id' => 'HARV-P']);
    $this->press('archive', (int) $other->id(), 'Archive');
    self::assertArrayNotHasKey((int) $other->id(), $this->assignments()->activeAccounts($this->projectId()));
    $saved = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($other->id());
    assert($saved instanceof Account);
    self::assertSame('HARV-P', $saved->get('external_id')->value);
    $form = $this->buildForm();
    self::assertSame('Pilot', $form['#bb_zone']['archived'][0]['cells']['name']['value']);
    self::assertSame('HARV-P', $form['#bb_zone']['archived'][0]['cells']['type']['value']);
    self::assertArrayNotHasKey((int) $other->id(), $form['controls']);
  }

  /**
   * The default has no Archive.
   *
   * A forged one matches no control and writes nothing.
   */
  public function testArchivingTheDefaultIsRefused(): void {
    $this->press('archive', $this->accountId, 'Archive', NULL);
    $reloaded = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($this->accountId);
    assert($reloaded instanceof Account);
    self::assertTrue((bool) $reloaded->get('active')->value);
    $default = $this->assignments()->defaultAccount($this->projectId());
    assert($default instanceof Account);
    self::assertSame($this->accountId, (int) $default->id());
  }

  /**
   * A row control that vanished since the page loaded acts on no account.
   *
   * Form API would otherwise take the first remaining button, another row's.
   */
  public function testStaleRowControlChangesNothing(): void {
    $kept = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Kept']);
    $gone = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Gone']);
    // Another tab archived it after this page rendered its Archive.
    $this->assignments()->saveAccount($this->projectId(), [
      'name' => 'Gone',
      'active' => FALSE,
    ], (int) $gone->id());

    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$this->project]);
    $form_state->setRequestMethod('POST');
    $form_state->setUserInput([
      'form_id' => 'bb_track_account',
      'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('bb_track_account')),
      'archive_' . $gone->id() => 'Archive',
    ]);
    try {
      $this->container->get('form_builder')->buildForm(AccountForm::class, $form_state);
    }
    catch (EnforcedResponseException) {
      // The redirect after a submit.
    }
    $default = $this->assignments()->defaultAccount($this->projectId());
    assert($default instanceof Account);
    self::assertSame($this->accountId, (int) $default->id());
    self::assertArrayHasKey((int) $kept->id(), $this->assignments()->activeAccounts($this->projectId()));
  }

  /**
   * A busy account lock is a message in the dialog, not an error page.
   */
  public function testBusyLockShowsMessage(): void {
    if ($this->container->get('database')->driver() === 'mysql') {
      // WorkTimeMutation uses GET_LOCK there, not the lock service.
      self::markTestSkipped('Holds the lock through the lock service only.');
    }
    $other_request = new DatabaseLockBackend($this->container->get('database'));
    self::assertTrue($other_request->acquire('bb_track:assignments'));
    $state = $this->submitDialog(NULL, ['name' => 'Kunde X', 'external_id' => 'HARV-2', 'active' => TRUE]);
    $other_request->release('bb_track:assignments');
    self::assertArrayHasKey('error', $this->container->get('messenger')->deleteAll());
    self::assertTrue($state->isRebuilding());
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadByProperties(['name' => 'Kunde X']));
  }

  /**
   * The dialog creates an unlinked, non-default account, then edits it.
   */
  public function testDialogCreatesAndEdits(): void {
    $state = $this->submitDialog(NULL, ['name' => 'Kunde X maintenance', 'external_id' => 'HARV-3', 'active' => TRUE]);
    self::assertSame([], $state->getErrors());
    $created = current($this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadByProperties(['name' => 'Kunde X maintenance']));
    assert($created instanceof Account);
    self::assertSame('HARV-3', $created->get('external_id')->value);
    self::assertFalse((bool) $created->get('is_default')->value);
    $default = $this->assignments()->defaultAccount($this->projectId());
    assert($default instanceof Account);
    self::assertSame($this->accountId, (int) $default->id());

    $this->submitDialog($created, ['name' => 'Kunde X', 'external_id' => 'HARV-4', 'active' => TRUE]);
    $saved = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($created->id());
    assert($saved instanceof Account);
    self::assertSame('Kunde X', (string) $saved->label());
    self::assertSame('HARV-4', $saved->get('external_id')->value);
    self::assertTrue((bool) $saved->get('active')->value);
  }

  /**
   * The dialog offers Active, on for a new account, and can deactivate one.
   */
  public function testDialogActiveDefaultsOnAndDeactivates(): void {
    $form = $this->container->get('form_builder')->getForm(AccountEditForm::class, $this->project, NULL);
    self::assertSame('checkbox', $form['fields']['active']['#type']);
    self::assertTrue($form['fields']['active']['#default_value']);

    $other = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Seasonal', 'external_id' => 'HARV-S']);
    // An unticked checkbox posts no value; FALSE would mean "not submitted".
    $state = $this->submitDialog($other, ['name' => 'Seasonal', 'external_id' => 'HARV-S', 'active' => NULL]);
    self::assertSame([], $state->getErrors());
    self::assertArrayNotHasKey((int) $other->id(), $this->assignments()->activeAccounts($this->projectId()));
  }

  /**
   * The dialog renders only the fields of the current variant, with a sentence.
   */
  public function testDialogShowsOnlyTheVariantsFields(): void {
    $form = $this->dialogForm(NULL, []);
    $fields = $form['fields'];
    self::assertSame(['time_material', 'fixed_fee', 'non_billable'], array_keys($fields['billing_type']['#options']));
    self::assertSame(['none', 'hours', 'amount'], array_keys($fields['kind']['budget_kind']['#options']));
    self::assertSame(['time_material', 'none'], [
      $fields['billing_type']['#default_value'],
      $fields['kind']['budget_kind']['#default_value'],
    ]);
    foreach ([$fields['billing_type'], $fields['kind']['budget_kind']] as $trigger) {
      self::assertSame('radios', $trigger['#type']);
      self::assertSame('change', $trigger['#attributes']['data-hx-trigger'] ?? NULL);
      self::assertSame('#bakers-track-account-terms', $trigger['#attributes']['data-hx-target'] ?? NULL);
    }

    $budget = ['budget_value', 'budget_resets_monthly'];
    $expected = [
      'time_material none' => ['hourly_rate'],
      'time_material hours' => ['hourly_rate', ...$budget],
      'time_material amount' => ['hourly_rate', ...$budget],
      'fixed_fee single' => ['fixed_fee', 'fee_planned', 'hourly_rate'],
      'fixed_fee milestones' => ['milestones', 'hourly_rate'],
      'fixed_fee monthly' => ['fixed_fee', 'month_first', 'month_last', 'hourly_rate'],
      'non_billable none' => [],
      'non_billable hours' => $budget,
    ];
    $sentences = [];
    foreach ($expected as $variant => $shown) {
      [$type, $kind] = explode(' ', $variant);
      $name = $type === 'fixed_fee' ? 'fee_kind' : 'budget_kind';
      $form = $this->dialogForm(NULL, ['billing_type' => $type, $name => $kind]);
      self::assertSame([$name], Element::children($form['fields']['kind']), $variant);
      self::assertEqualsCanonicalizing([...$shown, 'variant', 'note'], Element::children($form['fields']['terms']), $variant);
      $sentences[$type === 'fixed_fee' ? $kind : $type] = $form['fields']['terms']['note']['#props']['text'];
    }
    self::assertCount(5, array_unique($sentences));
    // A kind the new type does not have gives way to its first one.
    $form = $this->dialogForm(NULL, ['billing_type' => 'non_billable', 'budget_kind' => 'amount']);
    self::assertSame('none', $form['fields']['kind']['budget_kind']['#value']);
  }

  /**
   * A Fixed Fee account cannot be saved without its fee.
   */
  public function testDialogRejectsFixedFeeWithoutFee(): void {
    $values = [
      'name' => 'Fee less',
      'active' => TRUE,
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'single',
      'fixed_fee' => '',
    ];
    $state = $this->submitDialog(NULL, $values);
    self::assertSame(['fixed_fee'], array_keys($state->getErrors()));
    self::assertNull($this->named('Fee less'));

    $state = $this->submitDialog(NULL, ['fixed_fee' => '1500'] + $values);
    self::assertSame([], $state->getErrors());
    $saved = $this->named('Fee less');
    assert($saved instanceof Account);
    self::assertSame('fixed_fee', $saved->get('billing_type')->value);
    self::assertSame(1500.0, (float) $saved->get('fixed_fee')->value);
  }

  /**
   * Switching the type and saving leaves no value the new type does not show.
   */
  public function testDialogTypeSwitchClearsForeignValues(): void {
    $fixed = [
      'name' => 'Switching',
      'billing_type' => 'fixed_fee',
      'fixed_fee' => '1000',
      'hourly_rate' => '80',
    ];
    $account = $this->assignments()->saveAccount($this->projectId(), [
      'budget_kind' => 'hours',
      'budget_value' => '10',
      'budget_resets_monthly' => TRUE,
    ] + $fixed);
    // Values of the old type's fields still posted by the browser are ignored;
    // the hourly rate, shown for both types, is kept.
    $state = $this->submitDialog($account, [
      'name' => 'Switching',
      'active' => TRUE,
      'billing_type' => 'time_material',
      'budget_kind' => 'none',
      'fixed_fee' => '1000',
    ]);
    self::assertSame([], $state->getErrors());
    $terms = $this->terms($account);
    $terms[5] = (float) $terms[5];
    self::assertSame(['time_material', 'none', NULL, FALSE, NULL, 80.0], $terms);

    $this->assignments()->saveAccount($this->projectId(), $fixed, (int) $account->id());
    $state = $this->submitDialog($account, [
      'name' => 'Switching',
      'active' => TRUE,
      'billing_type' => 'non_billable',
      'hourly_rate' => '80',
    ]);
    self::assertSame([], $state->getErrors());
    self::assertSame(['non_billable', 'none', NULL, FALSE, NULL, NULL], $this->terms($account));
  }

  /**
   * Opening a variant and saving it unchanged changes no stored data.
   */
  public function testUnchangedSaveKeepsStoredData(): void {
    $variants = [
      'Time' => [
        'billing_type' => 'time_material',
        'hourly_rate' => '95.50',
        'budget_kind' => 'amount',
        'budget_value' => '900',
        'budget_resets_monthly' => TRUE,
      ],
      'Single' => [
        'billing_type' => 'fixed_fee',
        'fixed_fee' => '500',
        'fee_planned' => '2027-01-31',
        'budget_kind' => 'hours',
        'budget_value' => '10',
      ],
      'Monthly' => [
        'billing_type' => 'fixed_fee',
        'fee_kind' => 'monthly',
        'fixed_fee' => '500',
        'month_first' => '2027-01',
        'month_last' => '2027-06',
      ],
      'Internal' => [
        'billing_type' => 'non_billable',
        'budget_kind' => 'hours',
        'budget_value' => '20',
        'budget_resets_monthly' => TRUE,
      ],
    ];
    foreach ($variants as $name => $terms) {
      $account = $this->assignments()->saveAccount($this->projectId(), ['name' => $name] + $terms);
      $this->assertUnchangedSave($account);
    }
    // Stored by JSON:API, which does not trim.
    $account->set('name', ' Padded ')->save();
    $this->assertUnchangedSave($account);
    $this->milestoneFee($this->milestone(' Design ', '2027-01-31'), '700.50');
    $this->assertUnchangedSave($this->account());
  }

  /**
   * A fixed fee keeps a stored budget, which its dialog does not show.
   */
  public function testFixedFeeKeepsItsHiddenBudget(): void {
    $account = $this->assignments()->saveAccount($this->projectId(), [
      'name' => 'Fixed',
      'billing_type' => 'fixed_fee',
      'fixed_fee' => '500',
      'budget_kind' => 'hours',
      'budget_value' => '10',
    ]);
    self::assertSame([], $this->post($account, ['fixed_fee' => '600'])->getErrors());
    self::assertSame(['hours', 600.0], [$this->terms($account)[1], (float) $this->terms($account)[4]]);
  }

  /**
   * Locked controls are disabled with their reason; a forged value is refused.
   */
  public function testLockedFieldsSayWhyAndRefuseForgedValues(): void {
    $account = $this->assignments()->saveAccount($this->projectId(), [
      'name' => 'Single',
      'billing_type' => 'fixed_fee',
      'fixed_fee' => '500',
    ]);
    $this->container->get('bb_track.account_fees')->release($account, 'single');
    $fields = $this->dialogForm($account, [])['fields'];
    foreach ([
      $fields['billing_type'],
      $fields['kind']['fee_kind'],
      $fields['terms']['fixed_fee'],
      $fields['terms']['fee_planned'],
    ] as $locked) {
      self::assertTrue($locked['#disabled']);
      self::assertStringContainsString('released', (string) $locked['#description']);
    }
    self::assertEmpty($fields['terms']['hourly_rate']['#disabled'] ?? FALSE);

    $forged = $this->post($account, ['fixed_fee' => '1', 'hourly_rate' => '90']);
    self::assertSame(['fixed_fee'], array_keys($forged->getErrors()));
    self::assertNull($this->terms($account)[5]);
    self::assertSame(['billing_type'], array_keys($this->post($account, [
      'billing_type' => 'non_billable',
      'budget_kind' => 'none',
      'variant' => 'non_billable:none',
    ])->getErrors()));
    self::assertSame([], $this->post($account, ['hourly_rate' => '90'])->getErrors());
    self::assertSame([500.0, 90.0], array_map(floatval(...), array_slice($this->terms($account), 4)));
  }

  /**
   * Rows are added and removed in the form; only Save stores them.
   */
  public function testMilestoneRows(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $this->milestoneFee($design, '700.50');
    $account = $this->account();
    $state = $this->post($account, [], 'add_milestone', 'Add milestone');
    $rows = $state->getCompleteForm()['fields']['terms']['milestones'];
    self::assertSame('2 milestones · €700.50', $rows['#summary']);
    $added = array_values(array_diff(Element::children($rows), [$design->uuid(), 'add']))[0];
    self::assertSame('autofocus', $rows[$added]['name']['#attributes']['autofocus'] ?? NULL);

    $kept = ['removed' => '0', 'name' => 'Design', 'fee' => '700.50', 'date' => '2027-01-31'];
    $new = ['removed' => '0', 'name' => 'Launch', 'fee' => '', 'date' => ''];
    $state = $this->post($account, ['name' => 'Kept name', 'milestones' => [$design->uuid() => $kept, $added => $new]]);
    self::assertSame(["milestones][$added][fee"], array_keys($state->getErrors()));
    $form = $state->getCompleteForm()['fields'];
    self::assertSame('Kept name', $form['name']['#value']);
    self::assertSame('Launch', $form['terms']['milestones'][$added]['name']['#value']);
    self::assertSame('autofocus', $form['terms']['milestones'][$added]['fee']['#attributes']['autofocus'] ?? NULL);
    self::assertCount(1, $this->container->get('bb_track.account_fees')->fees($account));

    $rows = [$design->uuid() => ['removed' => '1'] + $kept, $added => ['fee' => '300'] + $new];
    $state = $this->post($account, ['milestones' => $rows]);
    self::assertSame([], $state->getErrors());
    self::assertSame(['Launch'], array_column($this->container->get('bb_track.account_fees')->fees($account), 'label'));
    self::assertNotNull($design::load($design->id()));

    // Nothing a browser posts, and no crash.
    $state = $this->post($account, ['milestones' => ['x' => 'y', $added => ['name' => ['z']]]]);
    self::assertNotSame([], $state->getErrors());
    self::assertSame(['Launch'], array_column($this->container->get('bb_track.account_fees')->fees($account), 'label'));
  }

  /**
   * A milestone locked on another account keeps name and date, not its own fee.
   */
  public function testMilestoneLockedOnAnotherAccount(): void {
    $milestone = $this->milestone('R&D', '2027-01-31');
    $this->milestoneFee($milestone, '500');
    $other = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Other']);
    $fees = $this->container->get('bb_track.account_fees');
    $terms = ['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones'];
    $other = $fees->saveFees($other, $terms, [['milestone' => $milestone, 'fee' => '300']]);
    $row = $this->dialogForm($other, [])['fields']['terms']['milestones'][$milestone->uuid()];
    self::assertSame('Remove milestone R&D', $row['remove']['#attributes']['aria-label']);
    self::assertFalse($row['name']['#disabled']);

    $fees->release($this->account(), 'milestone:' . $milestone->uuid());
    $row = $this->dialogForm($other, [])['fields']['terms']['milestones'][$milestone->uuid()];
    self::assertTrue($row['name']['#disabled']);
    self::assertFalse($row['fee']['#disabled']);
    self::assertTrue($row['date']['#disabled']);
    self::assertStringContainsString('released', (string) $row['name']['#description']);
    self::assertArrayHasKey('remove', $row);
    $this->assertUnchangedSave($other);
  }

  /**
   * Save after a type change the browser never refreshed for stores nothing.
   */
  public function testSwitchedTypeShowsItsFieldsFirst(): void {
    $account = $this->assignments()->saveAccount($this->projectId(), [
      'name' => 'Time',
      'billing_type' => 'time_material',
      'hourly_rate' => '80',
    ]);
    $state = $this->post($account, ['name' => 'Typed', 'billing_type' => 'fixed_fee']);
    self::assertSame([], $state->getErrors());
    self::assertTrue($state->isRebuilding());
    $fields = $state->getCompleteForm()['fields'];
    self::assertArrayHasKey('fixed_fee', $fields['terms']);
    self::assertSame(['Typed', '80'], [$fields['name']['#value'], $fields['terms']['hourly_rate']['#value']]);
    self::assertSame('time_material', $this->terms($account)[0]);
    self::assertNull($this->named('Typed'));

    // The next post is checked against its own type, not the rebuilt form's.
    $state = $this->post($account, [
      'billing_type' => 'non_billable',
      'variant' => 'fixed_fee:single',
      'form_build_id' => $state->getCompleteForm()['#build_id'],
    ]);
    self::assertTrue($state->isRebuilding());
    self::assertArrayHasKey('budget_kind', $state->getCompleteForm()['fields']['kind']);
    self::assertSame('time_material', $this->terms($account)[0]);
  }

  /**
   * The dialog renames and archives an account whose fee is locked.
   */
  public function testDialogEditsAccountWithLockedFee(): void {
    $values = ['active' => TRUE, 'billing_type' => 'fixed_fee', 'fee_kind' => 'single', 'fixed_fee' => '500'];
    $account = $this->assignments()->saveAccount($this->projectId(), ['name' => 'Single'] + $values);
    $this->container->get('bb_track.account_fees')->release($account, 'single');
    self::assertSame(['status'], $this->submitForMessages($account, ['name' => 'Released'] + $values));
    $released = $this->named('Released');
    assert($released instanceof Account);
    self::assertFalse($released->get('fee_released')->isEmpty());

    // The kind as the update stores it.
    $this->container->get('database')->update('bb_track_account')
      ->fields(['fee_kind' => 'single'])
      ->condition('id', $account->id())
      ->execute();
    $sheets = $this->container->get('bb_track.billing_sheets');
    $sheets->bill($sheets->create($released, '2026-08-01', '2026-08-31', NULL, NULL, ['single']), 'INV-1');
    self::assertSame(['error'], $this->submitForMessages($account, ['name' => 'Billed', 'fixed_fee' => '600'] + $values));
    // An unticked checkbox posts no value.
    self::assertSame(['status'], $this->submitForMessages($account, ['name' => 'Billed', 'active' => NULL] + $values));
    $billed = $this->named('Billed');
    assert($billed instanceof Account);
    self::assertFalse((bool) $billed->get('active')->value);
    self::assertFalse($billed->get('fee_released')->isEmpty());
    self::assertSame(500.0, (float) $billed->get('fixed_fee')->value);
  }

  /**
   * A non-numeric amount is a field error, not a failed write.
   */
  public function testDialogRejectsNonNumericAmount(): void {
    $state = $this->submitDialog(NULL, [
      'name' => 'Comma',
      'active' => TRUE,
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'single',
      'fixed_fee' => '1,5',
    ]);
    self::assertSame(['fixed_fee'], array_keys($state->getErrors()));
    self::assertNull($this->named('Comma'));
  }

  /**
   * A contributor without project update access reaches none of the routes.
   */
  public function testDeniedWithoutProjectUpdateAccess(): void {
    self::assertFalse($this->project->access('update', $this->peer));
    $access_manager = $this->container->get('access_manager');
    $parameters = ['bb_project' => $this->project->uuid(), 'bb_workspace' => 'week'];
    $routes = [
      'bb_track.account' => [],
      'bb_track.account_add' => [],
      'bb_track.account_edit' => ['bb_track_account' => $this->accountId],
    ];
    foreach ($routes as $route => $extra) {
      self::assertTrue($access_manager->checkNamedRoute($route, $parameters + $extra, $this->employee), $route);
      self::assertFalse($access_manager->checkNamedRoute($route, $parameters + $extra, $this->peer), $route);
    }
  }

  /**
   * The fixture account as stored.
   */
  private function account(): Account {
    $account = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($this->accountId);
    assert($account instanceof Account);
    return $account;
  }

  /**
   * The assignments service.
   */
  private function assignments(): WorkAssignments {
    return $this->container->get('bb_track.assignments');
  }

  /**
   * The fixture project's id.
   */
  private function projectId(): int {
    return (int) $this->project->id();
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
   * Builds the billing face for the fixture project.
   */
  private function buildForm(): array {
    return $this->container->get('form_builder')->getForm(AccountForm::class, $this->project);
  }

  /**
   * Presses one row's submit, asserting the outcome message type.
   *
   * @param string $action
   *   The control's action prefix.
   * @param int $id
   *   The row's account id.
   * @param string $label
   *   The control's label.
   * @param string|null $expected
   *   The expected message type, or NULL when nothing may happen.
   */
  private function press(string $action, int $id, string $label, ?string $expected = 'status'): void {
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$this->project]);
    $form_state->setValues([$action . '_' . $id => $label]);
    $this->container->get('form_builder')->submitForm(AccountForm::class, $form_state);
    $messages = $this->container->get('messenger')->deleteAll();
    if ($expected === NULL) {
      self::assertSame([], $messages);
      return;
    }
    self::assertArrayHasKey($expected, $messages, print_r($messages, TRUE));
  }

  /**
   * Builds the New (NULL) or Edit dialog as a refresh with posted input.
   *
   * @param \Drupal\bb_track\Entity\Account|null $account
   *   The account to edit, or NULL to create.
   * @param array<string, mixed> $input
   *   Posted input.
   */
  private function dialogForm(?Account $account, array $input): array {
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$this->project, $this->reloaded($account)]);
    $form_state->setUserInput($input);
    return $this->container->get('form_builder')->buildForm(AccountEditForm::class, $form_state);
  }

  /**
   * The account as the route loads it.
   */
  private function reloaded(?Account $account): ?Account {
    $loaded = $account === NULL ? NULL : $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($account->id());
    assert($loaded === NULL || $loaded instanceof Account);
    return $loaded;
  }

  /**
   * Asserts that saving the dialog as it opens writes no stored value.
   */
  private function assertUnchangedSave(Account $account): void {
    $tables = ['bb_track_account', 'bb_track_milestone_fee', 'bb_milestone'];
    $read = fn (): array => array_map(
      fn (string $table): array => array_map(
        static fn (object $row): array => array_diff_key((array) $row, ['changed' => TRUE]),
        $this->container->get('database')->select($table, 't')->fields('t')->orderBy('id')->execute()->fetchAll(),
      ),
      $tables,
    );
    $before = $read();
    self::assertSame([], $this->post($account, [])->getErrors(), (string) $account->label());
    self::assertSame(['status'], array_keys($this->container->get('messenger')->deleteAll()));
    self::assertSame($before, $read(), (string) $account->label());
  }

  /**
   * Posts the dialog as a browser does: what it shows, with these changes.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account to edit.
   * @param array<string, mixed> $changes
   *   Changed or forged input.
   * @param string $button
   *   The pressed button.
   * @param string $label
   *   Its label.
   */
  private function post(Account $account, array $changes, string $button = 'op', string $label = 'Save changes'): FormStateInterface {
    $input = $changes + [$button => $label] + self::shownInput($this->dialogForm($account, [])) + [
      'form_id' => 'bb_track_account_edit_form',
      'form_token' => $this->container->get('csrf_token')->get('form_token_placeholder_' . Crypt::hashBase64('bb_track_account_edit_form')),
    ];
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$this->project, $this->reloaded($account)]);
    // Static in Form API: an earlier post's errors would stop this one.
    $form_state->clearErrors();
    $form_state->setRequestMethod('POST');
    $form_state->setUserInput($input);
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->setMethod('POST');
    try {
      $this->container->get('form_builder')->buildForm(AccountEditForm::class, $form_state);
    }
    catch (EnforcedResponseException) {
      // The redirect after a submit.
    }
    $request->setMethod('GET');
    return $form_state;
  }

  /**
   * What a browser posts for the controls of a built form.
   *
   * @return array<string, mixed>
   *   Input; a disabled control, a button or an unticked checkbox posts none.
   */
  private static function shownInput(array $element): array {
    $input = [];
    $type = $element['#type'] ?? '';
    if (!empty($element['#input']) && !in_array($type, ['submit', 'radio', 'token'], TRUE)
      && empty($element['#disabled']) && ($type !== 'checkbox' || $element['#checked'])) {
      NestedArray::setValue($input, $element['#parents'], $element['#value']);
    }
    foreach (Element::children($element) as $key) {
      $input = NestedArray::mergeDeep($input, self::shownInput($element[$key]));
    }
    return $input;
  }

  /**
   * The stored account with this name, or NULL.
   */
  private function named(string $name): ?Account {
    $found = current($this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadByProperties(['name' => $name]));
    return $found instanceof Account ? $found : NULL;
  }

  /**
   * The account's stored terms: type, kind, value, reset, fee, rate.
   *
   * @return list<mixed>
   *   The six terms.
   */
  private function terms(Account $account): array {
    $stored = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($account->id());
    assert($stored instanceof Account);
    return [
      $stored->get('billing_type')->value,
      $stored->get('budget_kind')->value,
      $stored->get('budget_value')->value,
      (bool) $stored->get('budget_resets_monthly')->value,
      $stored->get('fixed_fee')->value,
      $stored->get('hourly_rate')->value,
    ];
  }

  /**
   * Submits the dialog and returns the types of the messages it shows.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account to edit.
   * @param array<string, mixed> $values
   *   Submitted values.
   *
   * @return list<string>
   *   Message types.
   */
  private function submitForMessages(Account $account, array $values): array {
    $this->submitDialog($account, $values);
    return array_keys($this->container->get('messenger')->deleteAll());
  }

  /**
   * Submits the New (NULL) or Edit dialog.
   *
   * @param \Drupal\bb_track\Entity\Account|null $account
   *   The account to edit, or NULL to create.
   * @param array<string, mixed> $values
   *   Submitted values.
   */
  private function submitDialog(?Account $account, array $values): FormStateInterface {
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$this->project, $this->reloaded($account)]);
    $form_state->setValues($values + ['op' => $account ? 'Save changes' : 'Create billing account']);
    $this->container->get('form_builder')->submitForm(AccountEditForm::class, $form_state);
    return $form_state;
  }

}
