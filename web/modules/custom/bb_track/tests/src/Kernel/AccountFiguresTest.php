<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Budget, recorded, remaining and ready to bill, for every account type.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountFiguresTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    // Already September in Auckland, still August in UTC.
    $this->config('system.date')->set('timezone.default', 'Pacific/Auckland')->save();
    $now = (int) strtotime('2026-08-31 20:00:00 UTC');
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn($now);
    $time->method('getCurrentTime')->willReturn($now);
    $this->container->set('datetime.time', $time);
    // Built with the real clock when setUp saved the account.
    $this->container->set('bb_track.account_fees', NULL);
  }

  /**
   * Billable time on no billed sheet is ready, drafts and approved included.
   */
  public function testTimeAndMaterials(): void {
    $this->terms(['hourly_rate' => '90', 'budget_kind' => 'hours', 'budget_value' => '10']);
    $billed = $this->worklog('2026-07-01', ['seconds' => 3600]);
    $draft = $this->worklog('2026-07-02', ['seconds' => 1800]);
    $this->worklog('2026-08-03', ['seconds' => 3600, 'state' => 'approved']);
    $this->worklog('2026-08-04', ['voided' => TRUE]);
    $this->worklog('2026-08-04', ['state' => 'proposed']);
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-07-01', '2026-07-01', [$billed->uuid()], NULL), 'INV-1');
    $this->sheets()->create($this->account(), '2026-07-02', '2026-07-02', [$draft->uuid()], NULL);
    $read = $this->read();
    self::assertSame(['hours', 9000, []], [$read['unit'], $read['rate'], $read['parts']]);
    self::assertSame($this->figures(36000, 9000, 22500, 27000, 5400, 13500), $read['total']);

    $this->terms(['hourly_rate' => '90', 'budget_kind' => 'amount', 'budget_value' => '1000']);
    self::assertSame($this->figures(100000, 9000, 22500, 77500, 5400, 13500), $this->read()['total']);
    $this->terms(['budget_kind' => 'amount', 'budget_value' => '1000']);
    self::assertSame($this->figures(100000, 9000, NULL, NULL, 5400, NULL), $this->read()['total']);
    $this->terms([]);
    self::assertSame([NULL, $this->figures(NULL, 9000, NULL, NULL, 5400, NULL)], [
      $this->read()['unit'],
      $this->read()['total'],
    ]);
  }

  /**
   * With a monthly reset the budget is this month's; ready stays all of it.
   */
  public function testMonthlyResetCountsTheCurrentMonth(): void {
    $this->terms(['budget_kind' => 'hours', 'budget_value' => '10', 'budget_resets_monthly' => TRUE]);
    $this->worklog('2026-08-31', ['seconds' => 7200]);
    $this->worklog('2026-09-01', ['seconds' => 3600]);
    self::assertSame($this->figures(36000, 3600, NULL, 32400, 10800, NULL), $this->read()['total']);
  }

  /**
   * This month's time stands beside the total, for every account type.
   */
  public function testMonthSecondsHoldThisMonthOnly(): void {
    $this->worklog('2026-08-31', ['seconds' => 7200]);
    $this->worklog('2026-09-01', ['seconds' => 3600]);
    foreach ([
      [],
      ['billing_type' => 'non_billable'],
      ['billing_type' => 'fixed_fee', 'fixed_fee' => '1000'],
    ] as $terms) {
      $this->terms($terms);
      $read = $this->read();
      self::assertSame([3600, 10800], [$read['month_seconds'] ?? NULL, $read['total']['recorded_seconds']]);
    }
  }

  /**
   * Non-billable time uses the hours budget, but is worth and bills nothing.
   */
  public function testNonBillableTimeIsNeverReady(): void {
    $this->account()->set('hourly_rate', '100.00')->set('budget_kind', 'hours')->set('budget_value', '10.00')->save();
    $this->worklog('2026-08-03', ['seconds' => 7200]);
    $this->makeNonBillable($this->worklog('2026-08-04', ['seconds' => 3600]));
    $total = $this->container->get('bb_track.account_figures')->read($this->account())['total'];
    self::assertSame([10800, 20000, 25200, 7200, 20000], [
      $total['recorded_seconds'],
      $total['recorded_amount'],
      $total['remaining'],
      $total['ready_seconds'],
      $total['ready_amount'],
    ]);
    $this->account()->set('budget_kind', 'amount')->set('budget_value', '500.00')->save();
    self::assertSame(30000, $this->container->get('bb_track.account_figures')->read($this->account())['total']['remaining']);
  }

  /**
   * Time on a non-billable account is never ready and has no price.
   */
  public function testNonBillable(): void {
    $this->worklog('2026-08-03', ['seconds' => 7200]);
    $this->terms(['billing_type' => 'non_billable', 'budget_kind' => 'hours', 'budget_value' => '10']);
    self::assertSame(['hours', NULL], [$this->read()['unit'], $this->read()['rate']]);
    self::assertSame($this->figures(36000, 7200, NULL, 28800, 0, 0), $this->read()['total']);
    $this->terms(['billing_type' => 'non_billable']);
    self::assertSame($this->figures(NULL, 7200, NULL, NULL, 0, 0), $this->read()['total']);
    // With a monthly reset only September counts.
    $this->terms([
      'billing_type' => 'non_billable',
      'budget_kind' => 'hours',
      'budget_value' => '10',
      'budget_resets_monthly' => TRUE,
    ]);
    $this->worklog('2026-09-01', ['seconds' => 3600]);
    self::assertSame($this->figures(36000, 3600, NULL, 32400, 0, 0), $this->read()['total']);
  }

  /**
   * The single fee is the budget; the rate only measures its use.
   */
  public function testSingleFee(): void {
    $this->worklog('2026-08-03', ['seconds' => 7200]);
    // A separate budget stays stored, but the fee is what counts.
    $this->terms([
      'billing_type' => 'fixed_fee',
      'fixed_fee' => '1000',
      'fee_planned' => '2026-01-01',
      'hourly_rate' => '100',
      'budget_kind' => 'hours',
      'budget_value' => '5',
    ]);
    $read = $this->read();
    self::assertSame(['amount', 10000], [$read['unit'], $read['rate']]);
    self::assertSame($this->figures(100000, 7200, 20000, 80000, 0, 0), $read['total']);
    self::assertSame(['single'], array_column($read['parts'], 'key'));
    self::assertSame($read['total'], $this->numbers($read['parts'][0]));

    $this->container->get('bb_track.account_fees')->release($this->account(), 'single');
    self::assertSame(100000, $this->read()['total']['ready_amount']);
    $this->sheetWithFees('draft', 'single')->set('state', 'billed')->save();
    self::assertSame(0, $this->read()['total']['ready_amount']);

  }

  /**
   * Without a rate only hours are known; money is null, not zero.
   */
  public function testFixedFeeWithoutRate(): void {
    $this->worklog('2026-08-03', ['seconds' => 7200]);
    $this->terms(['billing_type' => 'fixed_fee', 'fixed_fee' => '1000']);
    self::assertSame($this->figures(100000, 7200, NULL, NULL, 0, 0), $this->read()['total']);
  }

  /**
   * Time counts for the ticket's own or inherited milestone, if it has a fee.
   */
  public function testMilestones(): void {
    [$design, $launch, $unpaid] = [
      $this->milestone('Design', '2026-01-01'),
      $this->milestone('Launch'),
      $this->milestone('Unpaid'),
    ];
    $epic = $this->ticket(['milestone_id' => $design->id()]);
    $child = $this->ticket(['parent_id' => $epic->id()]);
    foreach ([
      [$epic, 3600],
      [$child, 1800],
      [$this->ticket(['milestone_id' => $unpaid->id()]), 600],
      [$this->ticket([]), 300],
    ] as [$ticket, $seconds]) {
      $this->worklog('2026-08-03', ['seconds' => $seconds, 'ticket_id' => $ticket->id()]);
    }
    $this->worklog('2026-08-03', ['seconds' => 60]);
    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'milestones',
      'hourly_rate' => '100',
    ], [
      ['milestone' => $design, 'fee' => '500'],
      ['milestone' => $launch, 'fee' => '700'],
    ]);
    $fees->release($this->account(), 'milestone:' . $design->uuid());
    $read = $this->read();
    self::assertSame($this->figures(120000, 6360, 17667, 102333, 0, 50000), $read['total']);
    self::assertSame(['Design', 'Launch'], array_column($read['parts'], 'label'));
    self::assertSame($this->figures(50000, 5400, 15000, 35000, 0, 50000), $this->numbers($read['parts'][0]));
    self::assertSame($this->figures(70000, 0, 0, 70000, 0, 0), $this->numbers($read['parts'][1]));
  }

  /**
   * A month is ready once it ended in the site time zone.
   */
  public function testMonths(): void {
    $this->terms([
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'hourly_rate' => '10',
      'month_first' => '2026-07',
    ]);
    $this->worklog('2026-06-30', ['seconds' => 3600]);
    $this->worklog('2026-08-31', ['seconds' => 7200]);
    $read = $this->read();
    self::assertSame(['month:2026-07', 'month:2026-08', 'month:2026-09'], array_column($read['parts'], 'key'));
    self::assertSame([10000, 10000, 0], array_column($read['parts'], 'ready_amount'));
    self::assertSame($this->figures(10000, 7200, 2000, 8000, 0, 10000), $this->numbers($read['parts'][1]));
    self::assertSame($this->figures(30000, 10800, 3000, 27000, 0, 20000), $read['total']);

    $this->terms([
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'month_first' => '2026-07',
      'month_last' => '2026-07',
    ]);
    self::assertSame(['month:2026-07'], array_column($this->read()['parts'], 'key'));
    $this->terms([
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'month_first' => '2027-01',
    ]);
    self::assertSame([[], 0], [$this->read()['parts'], $this->read()['total']['budget']]);
  }

  /**
   * A new monthly fee changes open months, not a billed one.
   */
  public function testBilledMonthKeepsItsAmount(): void {
    $monthly = ['billing_type' => 'fixed_fee', 'fee_kind' => 'monthly', 'month_first' => '2026-07'];
    $this->terms($monthly + ['fixed_fee' => '100']);
    $sheet = $this->sheetWithFees('billed', 'month:2026-07');
    $sheet->set('snapshot', json_encode([
      'fees' => [['key' => 'month:2026-07', 'label' => '2026-07', 'amount' => 10000]],
    ], JSON_THROW_ON_ERROR))->save();
    $this->terms($monthly + ['fixed_fee' => '150']);
    $parts = $this->read()['parts'];
    self::assertSame([10000, 15000, 15000], array_column($parts, 'budget'));
    self::assertSame([0, 15000, 0], array_column($parts, 'ready_amount'));
    self::assertSame('billed', $parts[0]['sheet']['state']);
  }

  /**
   * The figures of the fixture account.
   *
   * @return array<string, mixed>
   *   The figures.
   */
  private function read(): array {
    return $this->container->get('bb_track.account_figures')->read($this->account());
  }

  /**
   * A ticket of the fixture project.
   *
   * @param array<string, mixed> $values
   *   Extra field values.
   */
  private function ticket(array $values): ContentEntityInterface {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')
      ->create($values + ['title' => 'Work', 'project_id' => $this->project->id(), 'workflow' => 'bb_work']);
    assert($ticket instanceof ContentEntityInterface);
    $ticket->save();
    return $ticket;
  }

  /**
   * Figures in the order the service returns them.
   *
   * @return array<string, int|null>
   *   The figures.
   */
  private function figures(?int $budget, int $recorded, ?int $amount, ?int $remaining, int $ready, ?int $ready_amount): array {
    return [
      'budget' => $budget,
      'recorded_seconds' => $recorded,
      'recorded_amount' => $amount,
      'remaining' => $remaining,
      'ready_seconds' => $ready,
      'ready_amount' => $ready_amount,
    ];
  }

  /**
   * Only the figures of a part.
   *
   * @param array<string, mixed> $part
   *   A part.
   *
   * @return array<string, mixed>
   *   Its figures.
   */
  private function numbers(array $part): array {
    return array_intersect_key($part, $this->figures(0, 0, 0, 0, 0, 0));
  }

  /**
   * Stores exactly these terms on the fixture account.
   *
   * @param array<string, mixed> $terms
   *   The terms; absent ones are unset.
   */
  private function terms(array $terms): void {
    $this->container->get('bb_track.assignments')->saveAccount((int) $this->project->id(), [
      'name' => 'Project work',
    ] + $terms + ['billing_type' => 'time_material'], $this->accountId);
  }

}
