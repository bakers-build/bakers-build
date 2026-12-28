<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_track\AccountEditor;
use Drupal\bb_track\AccountFees;
use Drupal\bb_track\Entity\Account;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Stores an account with its milestones and fees together, or nothing.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountEditorTest extends WorkTimeTestBase {

  use FeeFixtureTrait;

  private const array PLAIN = ['name' => 'Project work', 'external_id' => '', 'active' => TRUE];
  private const array MILESTONES = ['billing_type' => 'fixed_fee', 'fee_kind' => 'milestones', 'hourly_rate' => '110'];
  private const string FIRST = '11111111-1111-4111-8111-111111111111';
  private const string SECOND = '22222222-2222-4222-8222-222222222222';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
  }

  /**
   * An added row creates a milestone, or reuses the project's one of that name.
   */
  public function testAddedRowsCreateOrReuseMilestones(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $rows = [
      self::FIRST => $this->row('design', '500'),
      self::SECOND => $this->row('Launch', '700.50', '2027-03-01'),
    ];
    self::assertSame([], $this->apply(self::MILESTONES, $rows));
    self::assertSame([
      ['Design', 50000, '2027-01-31'],
      ['Launch', 70050, '2027-03-01'],
    ], $this->stored());
    self::assertSame([(int) $design->id()], $this->milestoneIds('Design'));

    // A repeated post finds what the first one stored.
    self::assertSame([], $this->apply(self::MILESTONES, $rows));
    self::assertCount(2, $this->stored());
    self::assertCount(1, $this->milestoneIds('Launch'));
  }

  /**
   * A stored row renames its milestone; removing it drops only the fee.
   */
  public function testStoredRowsRenameAndDropFees(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $build = $this->milestone('Build');
    $this->milestone('Taken');
    $this->apply(self::MILESTONES, [
      self::FIRST => $this->row('Design', '500'),
      self::SECOND => $this->row('Build', '600'),
    ]);
    $rows = [
      $design->uuid() => $this->row('Concept', '550'),
      $build->uuid() => ['removed' => TRUE] + $this->row('Build', '600'),
    ];
    self::assertSame([], $this->apply(self::MILESTONES, $rows));
    // An emptied date of a stored row is a change, unlike an added row's.
    self::assertSame([['Concept', 55000, NULL]], $this->stored());
    self::assertSame([(int) $design->id()], $this->milestoneIds('Concept'));
    self::assertCount(1, $this->milestoneIds('Build'));

    $rows = [$design->uuid() => $this->row('Taken', '550')];
    self::assertSame(['milestones][' . $design->uuid() . '][name'], array_keys($this->apply(self::MILESTONES, $rows)));
    self::assertSame([['Concept', 55000, NULL]], $this->stored());
  }

  /**
   * Every wrong field of every row is named, and nothing is stored.
   */
  public function testRowErrorsStoreNothing(): void {
    $errors = $this->apply(['hourly_rate' => '-1'] + self::MILESTONES, [
      self::FIRST => $this->row('Design', '500'),
      self::SECOND => $this->row(' design ', '0', '2027-02-30'),
      '33333333-3333-4333-8333-333333333333' => $this->row('', ''),
    ], ['name' => ''] + self::PLAIN);
    self::assertEqualsCanonicalizing([
      'name',
      'hourly_rate',
      'milestones][' . self::SECOND . '][name',
      'milestones][' . self::SECOND . '][fee',
      'milestones][' . self::SECOND . '][date',
      'milestones][33333333-3333-4333-8333-333333333333][name',
      'milestones][33333333-3333-4333-8333-333333333333][fee',
    ], array_keys($errors));
    self::assertSame([], $this->milestoneIds('Design'));
    self::assertSame('time_material', $this->account()->get('billing_type')->value);
  }

  /**
   * A write that fails at the last step takes everything back.
   */
  public function testFailedWriteStoresNothing(): void {
    $this->container->get('database')->schema()->dropTable('bb_track_milestone_fee');
    try {
      $this->editor()->apply($this->project, NULL, ['name' => 'New'] + self::PLAIN + self::MILESTONES, [
        self::FIRST => $this->row('Design', '500'),
      ]);
      self::fail('The write succeeded.');
    }
    catch (\Throwable $error) {
      self::assertStringContainsString('bb_track_milestone_fee', $error->getMessage());
    }
    self::assertSame([], $this->milestoneIds('Design'));
    self::assertSame([], $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadByProperties(['name' => 'New']));
  }

  /**
   * A released milestone fee locks its row, the type and the kind of fee.
   */
  public function testReleasedMilestoneIsLocked(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $this->apply(self::MILESTONES, [self::FIRST => $this->row('Design', '500')]);
    $this->fees()->release($this->account(), 'milestone:' . $design->uuid());
    $row = 'milestones][' . $design->uuid();
    self::assertSame(['billing_type', 'fee_kind', $row], array_keys($this->editor()->locks($this->account())));

    $same = $this->row('Design', '500.00', '2027-01-31');
    $forged = [$design->uuid() => $this->row('Other', '1', '2028-01-01')];
    self::assertSame([$row . '][name', $row . '][fee', $row . '][date'], array_keys($this->apply(self::MILESTONES, $forged)));
    self::assertSame([$row], array_keys($this->apply(self::MILESTONES, [$design->uuid() => ['removed' => TRUE] + $same])));
    // Under a new key it is the same milestone.
    self::assertSame(['milestones][' . self::SECOND . '][fee'], array_keys($this->apply(self::MILESTONES, [
      self::SECOND => $this->row('Design', '1'),
    ])));
    self::assertSame(['billing_type'], array_keys($this->apply([
      'billing_type' => 'time_material',
      'budget_kind' => 'none',
    ], [])));

    self::assertSame([], $this->apply(['hourly_rate' => '95'] + self::MILESTONES, [
      $design->uuid() => $same,
      self::SECOND => $this->row('Launch', '700'),
    ]));
    self::assertSame(95.0, (float) $this->account()->get('hourly_rate')->value);
    self::assertCount(2, $this->stored());
  }

  /**
   * A release between opening and saving the dialog locks the milestone too.
   */
  public function testReleaseAfterLoadIsSeen(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $fee = $this->milestoneFee($design, '500');
    self::assertSame([['Design', 50000, '2027-01-31']], $this->stored());
    // Another request: this one's entity cache does not hear of it.
    $this->container->get('database')->update('bb_track_milestone_fee')->fields(['released' => 1])->condition('id', $fee->id())->execute();

    $row = 'milestones][' . $design->uuid();
    $errors = $this->editor()->apply($this->project, $this->accountId, self::PLAIN + self::MILESTONES, [
      $design->uuid() => $this->row('Other', '500', '2028-01-01'),
    ]);
    self::assertSame([$row . '][name', $row . '][date'], array_keys($errors));
    self::assertSame([['Design', 50000, '2027-01-31']], $this->stored());
  }

  /**
   * A milestone fee on a draft or billed sheet locks its row and names it.
   */
  public function testMilestoneOnSheetIsLocked(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $this->milestoneFee($design, '500');
    $row = 'milestones][' . $design->uuid();
    foreach (['draft', 'billed'] as $state) {
      $sheet = $this->sheetWithFees($state, 'milestone:' . $design->uuid());
      self::assertStringContainsString((string) $sheet->get('number')->value, $this->editor()->locks($this->account())[$row]);
      self::assertSame([$row . '][name', $row . '][fee', $row . '][date'], array_keys($this->apply(self::MILESTONES, [
        $design->uuid() => $this->row('Other', '1', '2028-01-01'),
      ])));
      $sheet->set('state', 'voided')->save();
    }
    self::assertSame([], $this->apply(self::MILESTONES, [$design->uuid() => $this->row('Other', '1', '2028-01-01')]));
  }

  /**
   * Another account cannot rename or re-date a milestone whose fee is locked.
   */
  public function testLockedMilestoneIsLockedForOtherAccounts(): void {
    $design = $this->milestone('Design', '2027-01-31');
    $this->milestoneFee($design, '500');
    $this->fees()->release($this->account(), 'milestone:' . $design->uuid());
    $other = (int) $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Other'])->id();
    $values = ['name' => 'Other'] + self::PLAIN + self::MILESTONES;
    $save = fn (array $rows): array => $this->editor()->apply($this->project, $other, $values, $rows);

    $added = $save([self::FIRST => $this->row('Design', '300', '2028-01-01')]);
    self::assertSame(['milestones][' . self::FIRST . '][date'], array_keys($added));
    self::assertSame([], $save([self::FIRST => $this->row('Design', '300')]));

    $row = 'milestones][' . $design->uuid();
    $errors = $save([$design->uuid() => $this->row('Concept', '300', '2028-01-01')]);
    self::assertSame([$row . '][name', $row . '][date'], array_keys($errors));
    self::assertStringContainsString('Project work', $errors[$row . '][name']);
    self::assertSame([['Design', 50000, '2027-01-31']], $this->stored());

    // Its own fee is not locked: it changes and goes.
    self::assertSame([], $save([$design->uuid() => $this->row('Design', '350', '2027-01-31')]));
    self::assertSame([], $save([$design->uuid() => ['removed' => TRUE] + $this->row('Design', '350', '2027-01-31')]));
  }

  /**
   * A release on an archived account locks without advice nobody can follow.
   */
  public function testArchivedAccountLocksWithoutTakeBackAdvice(): void {
    $design = $this->milestone('Design');
    $other = (int) $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Other'])->id();
    $values = ['name' => 'Other'] + self::PLAIN + self::MILESTONES;
    self::assertSame([], $this->editor()->apply($this->project, $other, $values, [self::FIRST => $this->row('Design', '300')]));
    $account = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($other);
    assert($account instanceof Account);
    $this->fees()->release($account, 'milestone:' . $design->uuid());
    $lock = 'milestones][' . $design->uuid() . '][name';
    self::assertStringContainsString('Take the release back', $this->editor()->locks($this->account())[$lock]);

    $archived = ['name' => 'Other', 'active' => FALSE];
    $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), $archived, $other);
    self::assertSame('On billing account Other, the fee is released. The account is archived, so this cannot be changed.', $this->editor()->locks($this->account())[$lock]);
  }

  /**
   * A stored name with outer spaces survives an unchanged save, locked or not.
   */
  public function testPaddedNameIsKept(): void {
    $padded = $this->milestone(' Design ', '2027-01-31');
    $this->milestoneFee($padded, '500');
    $rows = [$padded->uuid() => $this->row(' Design ', '500', '2027-01-31')];
    self::assertSame([], $this->apply(self::MILESTONES, $rows));
    self::assertSame([[' Design ', 50000, '2027-01-31']], $this->stored());

    // The spaces do not hide a second row of the same name.
    $twice = $rows + [self::SECOND => $this->row('design', '1')];
    self::assertSame(['milestones][' . self::SECOND . '][name'], array_keys($this->apply(self::MILESTONES, $twice)));

    $this->fees()->release($this->account(), 'milestone:' . $padded->uuid());
    self::assertSame([], $this->apply(['hourly_rate' => '95'] + self::MILESTONES, $rows));
    self::assertSame(95.0, (float) $this->account()->get('hourly_rate')->value);
    self::assertSame([[' Design ', 50000, '2027-01-31']], $this->stored());
  }

  /**
   * Stored names that differ only by outer spaces do not block a save.
   */
  public function testStoredTwinNamesAreKept(): void {
    $twin = $this->milestone('Twin');
    $padded = $this->milestone(' Twin');
    $this->milestoneFee($twin, '500');
    $this->milestoneFee($padded, '600');
    $rows = [
      $twin->uuid() => $this->row('Twin', '500'),
      $padded->uuid() => $this->row(' Twin', '600'),
    ];
    self::assertSame([], $this->apply(['hourly_rate' => '95'] + self::MILESTONES, $rows));
    self::assertEqualsCanonicalizing([['Twin', 50000, NULL], [' Twin', 60000, NULL]], $this->stored());

    // A changed or added name still collides, whichever row comes first.
    $renamed = [$twin->uuid() => $this->row('twin', '500')] + $rows;
    self::assertSame(['milestones][' . $padded->uuid() . '][name'], array_keys($this->apply(self::MILESTONES, $renamed)));
    $added = $rows + [self::SECOND => $this->row(' twin ', '1')];
    self::assertSame(['milestones][' . self::SECOND . '][name'], array_keys($this->apply(self::MILESTONES, $added)));
  }

  /**
   * Checking and saving leave the cached entities of the rest of the site.
   */
  public function testOtherCachedEntitiesStay(): void {
    $cache = $this->container->get('cache.entity');
    $cache->set('values:unrelated:1', 'kept');
    self::assertSame([], $this->apply(self::MILESTONES, [self::FIRST => $this->row('Design', '500')]));
    self::assertSame([], $this->apply(['billing_type' => 'time_material', 'budget_kind' => 'none']));
    self::assertNotFalse($cache->get('values:unrelated:1'));
  }

  /**
   * A dialog opened before a fee was removed does not bring it back.
   */
  public function testRemovedFeeStaysRemoved(): void {
    $design = $this->milestone('Design');
    $this->milestoneFee($design, '500');
    self::assertSame([], $this->apply(self::MILESTONES, [$design->uuid() => ['removed' => TRUE] + $this->row('Design', '500')]));
    self::assertSame([''], array_keys($this->apply(self::MILESTONES, [$design->uuid() => $this->row('Design', '500')])));
    self::assertSame([], $this->stored());
    self::assertSame([], $this->apply(self::MILESTONES, [self::FIRST => $this->row('Design', '500')]));
  }

  /**
   * A fee added elsewhere is not dropped by a dialog that never showed it.
   */
  public function testUnseenFeeIsKept(): void {
    $this->milestoneFee($this->milestone('Design'));
    self::assertSame([''], array_keys($this->apply(self::MILESTONES, [])));
    self::assertCount(1, $this->stored());
  }

  /**
   * A single fee locks with its release and names the sheet that holds it.
   */
  public function testSingleFeeLocks(): void {
    $terms = [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'single',
      'fixed_fee' => '500',
      'fee_planned' => '2027-01-31',
    ];
    self::assertSame([], $this->apply($terms));
    self::assertSame([], $this->editor()->locks($this->account()));
    $this->fees()->release($this->account(), 'single');
    self::assertSame(['billing_type', 'fee_kind', 'fixed_fee', 'fee_planned'], array_keys($this->editor()->locks($this->account())));
    self::assertSame(['fixed_fee', 'fee_planned'], array_keys($this->apply(['fixed_fee' => '600', 'fee_planned' => NULL] + $terms)));
    self::assertSame([], $this->apply(['hourly_rate' => '90'] + $terms));

    $sheet = $this->sheetWithFees('billed', 'single');
    self::assertStringContainsString((string) $sheet->get('number')->value, $this->editor()->locks($this->account())['fixed_fee']);
  }

  /**
   * A month on a sheet locks the first month and bounds the last one.
   */
  public function testTakenMonthLocks(): void {
    $terms = [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '500',
      'month_first' => '2026-01',
      'month_last' => NULL,
    ];
    self::assertSame([], $this->apply($terms));
    $this->sheetWithFees('draft', 'month:2026-03');
    self::assertSame(['billing_type', 'fee_kind', 'month_first'], array_keys($this->editor()->locks($this->account())));
    self::assertSame(['month_first'], array_keys($this->apply(['month_first' => '2026-02'] + $terms)));
    self::assertSame(['month_last'], array_keys($this->apply(['month_last' => '2026-02'] + $terms)));
    self::assertSame([], $this->apply(['month_last' => '2026-03', 'fixed_fee' => '600'] + $terms));
    self::assertSame(600.0, (float) $this->account()->get('fixed_fee')->value);
  }

  /**
   * A new type clears what it does not show; a fixed fee keeps its budget.
   */
  public function testTypeChangeClearsHiddenTerms(): void {
    $budget = ['budget_kind' => 'hours', 'budget_value' => '10', 'budget_resets_monthly' => TRUE];
    $fixed = ['billing_type' => 'fixed_fee', 'fee_kind' => 'single', 'fixed_fee' => '500'];
    self::assertSame([], $this->apply(['billing_type' => 'time_material', 'hourly_rate' => '90'] + $budget));
    self::assertSame([], $this->apply($fixed));
    self::assertSame(['none', NULL], [
      $this->account()->get('budget_kind')->value,
      $this->account()->get('budget_value')->value,
    ]);

    // Stored by a tool.
    $this->fees()->saveFees($this->account(), $budget, NULL);
    self::assertSame([], $this->apply(['fixed_fee' => '600'] + $fixed));
    self::assertSame('hours', $this->account()->get('budget_kind')->value);

    self::assertSame([], $this->apply(['billing_type' => 'non_billable', 'budget_kind' => 'none']));
    self::assertNull($this->account()->get('budget_value')->value);
    self::assertNull($this->account()->get('hourly_rate')->value);
    self::assertFalse((bool) $this->account()->get('budget_resets_monthly')->value);
  }

  /**
   * What the account as a whole refuses is said at the field that asks for it.
   */
  public function testAccountRulesNameTheirField(): void {
    $time = ['billing_type' => 'time_material', 'budget_kind' => 'none'];
    self::assertSame(['active'], array_keys($this->apply($time, [], ['active' => FALSE] + self::PLAIN)));
    $this->sheetWithFees('draft');
    self::assertSame(['billing_type'], array_keys($this->apply([
      'billing_type' => 'non_billable',
      'budget_kind' => 'none',
    ])));

    $other = $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Other']);
    self::assertSame([], $this->editor()->apply($this->project, (int) $other->id(), [
      'name' => 'Other',
      'external_id' => '',
      'active' => FALSE,
    ] + $time, []));
    // Archived meanwhile: a late save does not bring it back.
    self::assertSame([''], array_keys($this->editor()->apply($this->project, (int) $other->id(), [
      'name' => 'Other',
      'external_id' => '',
      'active' => TRUE,
    ] + $time, [])));
  }

  /**
   * One posted row.
   *
   * @return array{name: string, fee: string, date: string, removed: bool}
   *   The row.
   */
  private function row(string $name, string $fee, string $date = ''): array {
    return ['name' => $name, 'fee' => $fee, 'date' => $date, 'removed' => FALSE];
  }

  /**
   * Saves the fixture account, expecting check() to agree.
   *
   * @param array<string, mixed> $terms
   *   The shown terms.
   * @param array<string, array{name: string, fee: string, date: string, removed: bool}> $rows
   *   Milestone rows.
   * @param array<string, mixed> $plain
   *   Name, external ID and active.
   *
   * @return array<string, string>
   *   Errors.
   */
  private function apply(array $terms, array $rows = [], array $plain = self::PLAIN): array {
    $checked = $this->editor()->check($this->project, $this->accountId, $plain + $terms, $rows);
    $errors = $this->editor()->apply($this->project, $this->accountId, $plain + $terms, $rows);
    self::assertSame($checked, $errors);
    return $errors;
  }

  /**
   * The account's fees: label, cents and planned date.
   *
   * @return list<array{string, int, ?string}>
   *   Fees in order.
   */
  private function stored(): array {
    return array_values(array_map(
      static fn (array $fee): array => [$fee['label'], $fee['amount'], $fee['planned']],
      $this->fees()->fees($this->account()),
    ));
  }

  /**
   * Ids of the project's milestones of this name.
   *
   * @return list<int>
   *   Milestone ids.
   */
  private function milestoneIds(string $name): array {
    return array_map(intval(...), array_values($this->container->get('entity_type.manager')->getStorage('bb_milestone')->getQuery()
      ->accessCheck(FALSE)
      ->condition('name', $name)
      ->execute()));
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
   * The service under test.
   */
  private function editor(): AccountEditor {
    return $this->container->get('bb_track.account_editor');
  }

  /**
   * The fee service.
   */
  private function fees(): AccountFees {
    return $this->container->get('bb_track.account_fees');
  }

}
