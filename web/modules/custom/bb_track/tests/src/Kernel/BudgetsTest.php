<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Statistics\Budgets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The accounts of the Budgets tab: who sees which, filters and sums.
 */
#[CoversClass(Budgets::class)]
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BudgetsTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
  }

  /**
   * Another lead's private project and other workspaces leave no trace.
   */
  public function testHiddenAccountsLeaveNoTrace(): void {
    $this->terms(['billing_type' => 'time_material', 'hourly_rate' => '100']);
    $this->worklog($this->day());
    $stranger = $this->createUser([], 'stranger');
    $secret = $this->project('Secret', 'SECRET', 'Hidden customer');
    $hidden = $this->accountOf($secret, [
      'name' => 'Secret work',
      'billing_type' => 'time_material',
      'hourly_rate' => '100',
    ]);
    $this->worklog($this->day(), ['project_id' => $secret->id(), 'account_id' => $hidden->id()]);
    $secret->set('owner_user_id', $stranger->id())->set('teams', [])->save();
    $workspace = $this->container->get('entity_type.manager')->getStorage('bb_workspace')
      ->create(['name' => 'Elsewhere', 'slug' => 'elsewhere', 'owner_user_id' => $stranger->id()]);
    $workspace->save();
    $this->project('Foreign', 'FOREIGN', 'Foreign customer', (int) $workspace->id());

    $read = $this->read();
    self::assertSame(['Project work'], $this->names($read));
    self::assertSame([1, 10000, 0], [$read['all'], $read['ready'], $read['unknown']]);
    self::assertSame(['Customer'], array_column($read['options']['group'], 'label'));
    self::assertSame(['Work'], array_column($read['options']['project'], 'label'));
    // Asking for the hidden project does not confirm that it exists.
    $asked = $this->read('active', ['project' => [$secret->uuid()]]);
    self::assertSame([], $asked['filters']);
    self::assertSame(['Project work'], $this->names($asked));
  }

  /**
   * Who may see the project but not its prices gets no row.
   */
  public function testAccountsWithoutReadablePricesAreLeftOut(): void {
    $this->container->get('current_user')->setAccount($this->peer);
    self::assertTrue($this->account()->access('view'));
    $read = $this->read();
    self::assertSame([[], 0], [$read['rows'], $read['all']]);
  }

  /**
   * Filters combine; the count still says how many there are in all.
   */
  public function testFiltersCombine(): void {
    $this->terms([
      'billing_type' => 'time_material',
      'hourly_rate' => '100',
      'budget_kind' => 'amount',
      'budget_value' => '50',
    ]);
    $this->worklog($this->day());
    $shop = $this->project('Shop', 'SHOP', 'Bakery');
    $this->accountOf($shop, [
      'name' => 'Shop fee',
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'single',
      'fixed_fee' => '900',
      'hourly_rate' => '90',
    ]);
    $this->accountOf($shop, ['name' => 'Favours', 'billing_type' => 'non_billable'], FALSE);
    $old = $this->accountOf($shop, ['name' => 'Old', 'billing_type' => 'time_material'], FALSE);
    $old->set('active', FALSE)->save();

    // By customer, then by name.
    self::assertSame(['Favours', 'Shop fee', 'Project work'], $this->names($this->read()));
    self::assertSame(4, $this->read()['all']);
    self::assertSame(['Old'], $this->names($this->read('archived')));
    self::assertSame(['Project work'], $this->names($this->read('active', ['status' => ['over']])));
    self::assertSame(['Shop fee'], $this->names($this->read('active', ['status' => ['within']])));
    self::assertSame(['Favours', 'Shop fee'], $this->names($this->read('active', ['status' => ['none', 'within']])));
    $group = $shop->get('group_id')->entity?->uuid();
    self::assertSame(['Shop fee'], $this->names($this->read('active', ['group' => [$group], 'type' => ['fixed_fee']])));
    self::assertSame([], $this->names($this->read('active', [
      'project' => [$this->project->uuid()],
      'type' => ['fixed_fee'],
    ])));
    $unknown = $this->read('active', ['type' => ['gift', ['nested']], 'status' => 'over', 'colour' => ['red']]);
    self::assertSame([], $unknown['filters']);
    self::assertCount(3, $unknown['rows']);
  }

  /**
   * Money without a rate is unknown: in no status and named beside the total.
   */
  public function testMissingRateIsUnknown(): void {
    $this->terms(['billing_type' => 'time_material', 'budget_kind' => 'amount', 'budget_value' => '50']);
    $this->worklog($this->day());
    $read = $this->read();
    self::assertSame([0, 1], [$read['ready'], $read['unknown']]);
    self::assertNull($read['rows'][0]['status']);
    foreach (Budgets::STATUSES as $status) {
      self::assertSame([], $this->read('active', ['status' => [$status]])['rows'], $status);
    }
  }

  /**
   * Without open time nothing is ready, whatever an hour would cost.
   */
  public function testNoTimeIsNotUnknown(): void {
    $this->terms(['billing_type' => 'time_material']);
    $read = $this->read();
    self::assertSame([0, 0, 0], [$read['rows'][0]['ready'], $read['ready'], $read['unknown']]);
    $this->worklog($this->day());
    $read = $this->read();
    self::assertSame([NULL, 0, 1], [$read['rows'][0]['ready'], $read['ready'], $read['unknown']]);
  }

  /**
   * A monthly fee shows this month, later its last one, before that none.
   */
  public function testMonthlyFeeShowsOneMonth(): void {
    $monthly = ['billing_type' => 'fixed_fee', 'fee_kind' => 'monthly', 'fixed_fee' => '100', 'hourly_rate' => '10'];
    $this->terms($monthly + ['month_first' => $this->month('-2 months')]);
    $this->worklog($this->day());
    $row = $this->read()['rows'][0];
    self::assertSame([$this->month(), 10000, 1000], [
      $row['month'],
      $row['shown']['budget'],
      $row['shown']['recorded_amount'],
    ]);
    // Every ended month is ready, not only the one shown.
    self::assertSame(20000, $this->read()['ready']);
    self::assertSame('within', $row['status']);

    $this->terms($monthly + ['month_first' => $this->month('-2 months'), 'month_last' => $this->month('-1 month')]);
    self::assertSame($this->month('-1 month'), $this->read()['rows'][0]['month']);

    $this->terms($monthly + ['month_first' => $this->month('+1 month')]);
    $row = $this->read()['rows'][0];
    self::assertSame(['none', NULL], [$row['status'], $row['shown']['budget']]);
  }

  /**
   * A monthly reset belongs to hourly budgets; a fixed fee ignores it.
   */
  public function testMonthlyResetOnlyCountsForHourlyBudgets(): void {
    $reset = [
      'hourly_rate' => '50',
      'budget_kind' => 'hours',
      'budget_value' => '5',
      'budget_resets_monthly' => TRUE,
    ];
    $this->worklog('2020-01-15');
    $this->worklog($this->day());
    $this->terms(['billing_type' => 'time_material'] + $reset);
    $row = $this->read()['rows'][0];
    self::assertSame([$this->month(), 18000, 3600], [
      $row['month'],
      $row['shown']['budget'],
      $row['shown']['recorded_seconds'],
    ]);

    $this->terms(['billing_type' => 'fixed_fee', 'fee_kind' => 'single', 'fixed_fee' => '900'] + $reset);
    $row = $this->read()['rows'][0];
    self::assertSame([NULL, 90000, 7200], [
      $row['month'],
      $row['shown']['budget'],
      $row['shown']['recorded_seconds'],
    ]);
  }

  /**
   * Why a row has no new sheet: all on a draft, or no fee released.
   */
  public function testNoteSaysWhyNothingIsFree(): void {
    $this->terms(['billing_type' => 'time_material', 'hourly_rate' => '100']);
    $this->worklog($this->day());
    $row = $this->read()['rows'][0];
    self::assertSame([TRUE, NULL], [$row['proposal'] !== NULL, $row['note']]);

    $this->sheets()->create($this->account(), $this->day(), $this->day(), NULL, NULL);
    $row = $this->read()['rows'][0];
    self::assertSame([NULL, 'draft', 10000], [
      $row['proposal'],
      $row['note'],
      $row['figures']['total']['ready_amount'],
    ]);
    // A budget of exactly nothing left is not exceeded.
    $this->terms([
      'billing_type' => 'time_material',
      'hourly_rate' => '100',
      'budget_kind' => 'hours',
      'budget_value' => '1',
    ]);
    self::assertSame('within', $this->read()['rows'][0]['status']);
  }

  /**
   * An unreleased fee is the reason until it is released.
   */
  public function testUnreleasedFee(): void {
    $this->terms(['billing_type' => 'fixed_fee', 'fee_kind' => 'single', 'fixed_fee' => '900']);
    $row = $this->read()['rows'][0];
    self::assertSame([NULL, 'unreleased'], [$row['proposal'], $row['note']]);
    // A draft that holds only time does not hold the fee.
    $this->worklog($this->day());
    $this->sheets()->create($this->account(), $this->day(), $this->day(), NULL, NULL);
    self::assertSame('unreleased', $this->read()['rows'][0]['note']);
    $this->container->get('bb_track.account_fees')->release($this->account(), 'single');
    $row = $this->read()['rows'][0];
    self::assertSame([['single'], NULL], [array_keys($row['proposal']['fees']), $row['note']]);
    $this->sheets()->create($this->account(), $this->day(), $this->day(), NULL, NULL, ['single']);
    $row = $this->read()['rows'][0];
    self::assertSame([NULL, 'draft'], [$row['proposal'], $row['note']]);
  }

  /**
   * Reads the fixture workspace's accounts.
   *
   * @param string $state
   *   Either `active` or `archived`.
   * @param array<string, mixed> $filters
   *   The requested filters.
   *
   * @return array<string, mixed>
   *   The result.
   */
  private function read(string $state = 'active', array $filters = []): array {
    $budgets = $this->container->get('bb_track.budgets');
    assert($budgets instanceof Budgets);
    return $budgets->read($this->fixtureWorkspace(), $state, $filters);
  }

  /**
   * The account names of the rows, in order.
   *
   * @param array<string, mixed> $read
   *   What read() returned.
   *
   * @return list<string>
   *   The names.
   */
  private function names(array $read): array {
    return array_values(array_map(static fn (array $row): string => (string) $row['account']->label(), $read['rows']));
  }

  /**
   * Stores these terms on the fixture account.
   *
   * @param array<string, mixed> $terms
   *   The terms.
   */
  private function terms(array $terms): void {
    $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), ['name' => 'Project work'] + $terms, $this->accountId);
  }

  /**
   * A project under a customer of its own.
   */
  private function project(string $name, string $key, string $customer, ?int $workspace = NULL): BbProjectInterface {
    $types = $this->container->get('entity_type.manager');
    $owner = $this->project->get('owner_user_id')->target_id;
    $group = $types->getStorage('bb_group')
      ->create([
        'name' => $customer,
        'workspace_id' => $workspace ?? $this->fixtureWorkspace()->id(),
        'owner_user_id' => $owner,
      ]);
    $group->save();
    $project = $types->getStorage('bb_project')
      ->create([
        'name' => $name,
        'key' => $key,
        'group_id' => $group->id(),
        'teams' => $this->project->get('teams')->getValue(),
        'owner_user_id' => $owner,
      ]);
    assert($project instanceof BbProjectInterface);
    $project->save();
    return $project;
  }

  /**
   * An account of the project: its default one, or one more.
   *
   * @param \Drupal\bb_core\Entity\BbProjectInterface $project
   *   The project.
   * @param array<string, mixed> $values
   *   Name and terms.
   * @param bool $default
   *   Whether to change the project's default account instead of adding one.
   */
  private function accountOf(BbProjectInterface $project, array $values, bool $default = TRUE): Account {
    $assignments = $this->container->get('bb_track.assignments');
    return $assignments->saveAccount((int) $project->id(), $values, $default ? (int) $assignments->defaultAccount((int) $project->id())->id() : NULL);
  }

  /**
   * The first day of the current month.
   */
  private function day(): string {
    return $this->month() . '-01';
  }

  /**
   * A month relative to the current one, YYYY-MM.
   */
  private function month(string $offset = 'now'): string {
    $current = $this->container->get('bb_track.account_fees')->currentMonth();
    return (new \DateTimeImmutable($current . '-01'))->modify($offset === 'now' ? '+0 days' : $offset)->format('Y-m');
  }

}
