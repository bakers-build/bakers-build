<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Worklog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reading billing sheets: header, money, budget, people, tickets; listing.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class BillingSheetsReadTest extends WorkTimeTestBase {

  use BillingSheetFixtureTrait;
  use FeeFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installFees();
    $this->account()->set('hourly_rate', '80.00')->set('external_id', 'EXT-7')->save();
  }

  /**
   * Time and material: each person's cents, summed; rows and tickets.
   */
  public function testTimeAndMaterialSumsPersonAmounts(): void {
    $design = $this->ticket('Design');
    $build = $this->ticket('Build');
    $first = $this->worklog('2026-08-04', ['seconds' => 3600, 'ticket_id' => $design->id(), 'description' => 'Sketch']);
    $second = $this->worklog('2026-08-03', ['seconds' => 1800, 'ticket_id' => $build->id(), 'description' => 'Wire']);
    $own = $this->worklog('2026-08-05', [
      'seconds' => 1800,
      'ticket_id' => $design->id(),
      'owner' => $this->employee->id(),
    ]);
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, 'August');

    $read = $this->sheets()->read($sheet);
    self::assertSame($sheet->uuid(), $read['uuid']);
    self::assertSame('BS-' . date('Y') . '-0001', $read['number']);
    self::assertSame('draft', $read['state']);
    self::assertNull($read['external_reference']);
    self::assertSame(['uuid' => $this->account()->uuid(), 'name' => 'Project work', 'external_id' => 'EXT-7'], $read['account']);
    self::assertSame(['uuid' => $this->project->uuid(), 'name' => 'Work'], $read['project']);
    self::assertSame('time_material', $read['billing_type']);
    self::assertSame(['2026-08-01', '2026-08-31'], [$read['period_from'], $read['period_to']]);
    self::assertSame('August', $read['note']);
    self::assertSame(['uid' => (int) $this->employee->id(), 'name' => 'employee'], $read['created_by']);
    self::assertIsInt($read['created']);
    self::assertNull($read['billed']);
    self::assertNull($read['billed_by']);
    self::assertSame($this->totals(7200, 2, 2, 8000, 16000, 'time_material'), $read['totals']);
    self::assertNull($read['budget']);
    self::assertSame([
      [
        'uid' => (int) $this->employee->id(),
        'name' => 'employee',
        'seconds' => 1800,
        'amount' => 4000,
        'rows' => [$this->row($own, $design, 'Work', '2026-08-05', 1800)],
      ],
      [
        'uid' => (int) $this->peer->id(),
        'name' => 'peer',
        'seconds' => 5400,
        'amount' => 12000,
        'rows' => [
          $this->row($second, $build, 'Wire', '2026-08-03', 1800),
          $this->row($first, $design, 'Sketch', '2026-08-04', 3600),
        ],
      ],
    ], $read['persons']);
    self::assertSame([
      ['identifier' => $build->getIdentifier(), 'title' => 'Build', 'seconds' => 1800],
      ['identifier' => $design->getIdentifier(), 'title' => 'Design', 'seconds' => 5400],
    ], $this->sortedTickets($read['tickets']));
  }

  /**
   * Fixed fee: the sheet's fees are the amount, hours are information only.
   */
  public function testFixedFeesAreTheAmount(): void {
    $this->account()->set('billing_type', 'fixed_fee')->set('fixed_fee', '1500.00')->set('hourly_rate', NULL)->save();
    $this->worklog('2026-08-04', ['seconds' => 5400]);
    $this->worklog('2026-08-05', ['seconds' => 1800]);
    $read = $this->sheets()->read($this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL));
    self::assertSame($this->totals(7200, 1, 0, NULL, NULL, 'fixed_fee'), $read['totals']);
    self::assertSame([], $read['fees']);
    self::assertNull($read['persons'][0]['amount']);
    self::assertSame([['identifier' => NULL, 'title' => NULL, 'seconds' => 7200]], $read['tickets']);

    $fees = $this->container->get('bb_track.account_fees');
    [$design, $launch, $later] = [$this->milestone('Design'), $this->milestone('Launch'), $this->milestone('Later')];
    $fees->saveFees($this->account(), ['fee_kind' => 'milestones'], [
      ['milestone' => $design, 'fee' => '500'],
      ['milestone' => $launch, 'fee' => '700.50'],
      ['milestone' => $later, 'fee' => '100'],
    ]);
    $keys = ['milestone:' . $design->uuid(), 'milestone:' . $launch->uuid()];
    array_map(fn(string $key) => $fees->release($this->account(), $key), $keys);
    $sheet = $this->sheets()->create($this->account(), '2026-09-01', '2026-09-30', NULL, NULL, $keys);
    $read = $this->sheets()->read($sheet);
    self::assertSame([
      ['key' => $keys[0], 'label' => 'Design', 'amount' => 50000],
      ['key' => $keys[1], 'label' => 'Launch', 'amount' => 70050],
    ], $read['fees']);
    self::assertSame($this->totals(0, 0, 0, NULL, 120050, 'fixed_fee'), $read['totals']);
    self::assertSame(['type' => 'amount', 'total' => 130050, 'before' => 0, 'this' => 120050, 'remaining' => 10000], $read['budget']);

    // A billed sheet keeps the name the milestone had.
    $this->sheets()->bill($sheet, 'INV-1');
    $design->set('name', 'Concept')->save();
    self::assertSame('Design', $this->sheets()->read($sheet)['fees'][0]['label']);
  }

  /**
   * A new monthly fee changes a draft, never the billed month.
   */
  public function testMonthlyFeeChangeKeepsBilledMonths(): void {
    $fees = $this->container->get('bb_track.account_fees');
    $fees->saveFees($this->account(), [
      'billing_type' => 'fixed_fee',
      'fee_kind' => 'monthly',
      'fixed_fee' => '100',
      'month_first' => '2026-01',
    ], NULL);
    $billed = $this->sheets()->bill($this->sheets()->create($this->account(), '2026-01-01', '2026-01-31', NULL, NULL, [
      'month:2026-01',
    ]), 'INV-1');
    $draft = $this->sheets()->create($this->account(), '2026-02-01', '2026-02-28', NULL, NULL, ['month:2026-02']);
    $fees->saveFees($this->account(), ['fixed_fee' => '150'], NULL);
    self::assertSame(10000, $this->sheets()->read($billed)['totals']['amount']);
    self::assertSame([['key' => 'month:2026-02', 'label' => '2026-02', 'amount' => 15000]], $this->sheets()->read($draft)['fees']);
  }

  /**
   * A deleted or voided worklog drops out of a draft's live totals.
   */
  public function testDeletedOrVoidedMembersLeaveTheDraft(): void {
    $kept = $this->worklog('2026-08-04');
    $deleted = $this->worklog('2026-08-05');
    $voided = $this->worklog('2026-08-06');
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $deleted->delete();
    $this->voidWorklog($voided);
    $read = $this->sheets()->read($sheet);
    self::assertSame(3600, $read['totals']['seconds']);
    self::assertSame(8000, $read['totals']['amount']);
    self::assertSame([$kept->uuid()], array_column($read['persons'][0]['rows'], 'worklog'));
  }

  /**
   * Budget before counts the account's other billed sheets, per month on reset.
   */
  public function testBudgetBeforeThisAndRemaining(): void {
    $this->account()->set('budget_kind', 'hours')->set('budget_value', '10.00')->set('budget_resets_monthly', TRUE)->save();
    $this->worklog('2026-08-05', ['seconds' => 7200]);
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-01', '2026-08-15', NULL, NULL), 'INV-1');
    $this->worklog('2026-07-10', ['seconds' => 3600]);
    $this->sheets()->bill($this->sheets()->create($this->account(), '2026-07-01', '2026-07-31', NULL, NULL), 'INV-2');
    // Billed, then voided: counts no more, and its hour is open again.
    $this->worklog('2026-08-25', ['seconds' => 3600]);
    $this->sheets()->void($this->sheets()->bill($this->sheets()->create($this->account(), '2026-08-16', '2026-08-31', NULL, NULL), 'INV-3'));
    $this->worklog('2026-08-20', ['seconds' => 10800]);
    $sheet = $this->sheets()->create($this->account(), '2026-08-16', '2026-08-31', NULL, NULL);

    self::assertSame(['type' => 'hours', 'total' => 36000, 'before' => 7200, 'this' => 14400, 'remaining' => 14400], $this->sheets()->read($sheet)['budget']);
    $this->account()->set('budget_resets_monthly', FALSE)->save();
    self::assertSame(['type' => 'hours', 'total' => 36000, 'before' => 10800, 'this' => 14400, 'remaining' => 10800], $this->sheets()->read($sheet)['budget']);
    $this->account()->set('budget_kind', 'amount')->set('budget_value', '500.00')->save();
    self::assertSame(['type' => 'amount', 'total' => 50000, 'before' => 24000, 'this' => 32000, 'remaining' => -6000], $this->sheets()->read($sheet)['budget']);
  }

  /**
   * Non-billable time uses the hours budget, not an amount budget.
   */
  public function testNonBillableTimeUsesTheHoursBudget(): void {
    $this->account()->set('budget_kind', 'hours')->set('budget_value', '10.00')->set('budget_resets_monthly', TRUE)->save();
    $this->worklog('2026-08-04', ['seconds' => 3600]);
    foreach (['2026-08-05', '2026-07-05'] as $date) {
      $this->makeNonBillable($this->worklog($date, ['seconds' => 1800]));
    }
    $voided = $this->worklog('2026-08-06', ['seconds' => 7200]);
    $this->makeNonBillable($voided);
    $this->voidWorklog($voided);
    $sheet = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $before = fn (): mixed => $this->sheets()->read($sheet)['budget']['before'] ?? NULL;

    self::assertSame(['type' => 'hours', 'total' => 36000, 'before' => 1800, 'this' => 3600, 'remaining' => 30600], $this->sheets()->read($sheet)['budget']);
    $this->account()->set('budget_resets_monthly', FALSE)->save();
    self::assertSame(3600, $before());
    $this->account()->set('budget_kind', 'amount')->set('budget_value', '500.00')->save();
    self::assertSame(0, $before());
  }

  /**
   * The list filters by workspace, account, state and period, and pages.
   */
  public function testListFiltersAndPages(): void {
    $this->worklog('2026-07-10');
    $july = $this->sheets()->bill($this->sheets()->create($this->account(), '2026-07-01', '2026-07-31', NULL, NULL), 'INV-7');
    $this->worklog('2026-08-10', ['seconds' => 1800]);
    $august = $this->sheets()->create($this->account(), '2026-08-01', '2026-08-31', NULL, NULL);
    $workspace = (int) $this->fixtureWorkspace()->id();

    $all = $this->sheets()->list(['workspace' => $workspace], 50, 0);
    self::assertSame(2, $all['total']);
    self::assertSame([$august->uuid(), $july->uuid()], array_column($all['rows'], 'uuid'));
    self::assertSame([
      'uuid' => $july->uuid(),
      'number' => $july->get('number')->value,
      'state' => 'billed',
      'account' => ['uuid' => $this->account()->uuid(), 'name' => 'Project work'],
      'project' => ['uuid' => $this->project->uuid(), 'name' => 'Work'],
      'period_from' => '2026-07-01',
      'period_to' => '2026-07-31',
      'seconds' => 3600,
      'amount' => 8000,
      'external_reference' => 'INV-7',
    ], $all['rows'][1]);

    $page = $this->sheets()->list(['workspace' => $workspace], 1, 1);
    self::assertSame(2, $page['total']);
    self::assertSame([$july->uuid()], array_column($page['rows'], 'uuid'));
    $uuids = fn(array $filters): array => array_column($this->sheets()->list($filters + ['workspace' => $workspace], 50, 0)['rows'], 'uuid');
    self::assertSame([$august->uuid()], $uuids(['state' => 'draft']));
    self::assertSame([$july->uuid()], $uuids(['from' => '2026-07-15', 'to' => '2026-07-31']));
    self::assertSame([$august->uuid(), $july->uuid()], $uuids(['from' => '2026-07-31', 'to' => '2026-08-01']));
    $filters = ['project' => (int) $this->project->id(), 'account' => $this->accountId];
    self::assertSame([$august->uuid(), $july->uuid()], $uuids($filters));
    self::assertSame([], $uuids(['account' => (int) $this->accountId + 100]));
    self::assertSame([], $this->sheets()->list(['workspace' => $workspace + 100], 50, 0)['rows']);
    $this->expectException(\InvalidArgumentException::class);
    $this->sheets()->list([], 50, 0);
  }

  /**
   * The expected totals.
   *
   * @return array<string, mixed>
   *   The totals.
   */
  private function totals(int $seconds, int $people, int $tickets, ?int $rate, ?int $amount, string $type): array {
    return [
      'seconds' => $seconds,
      'people' => $people,
      'tickets' => $tickets,
      'rate' => $rate,
      'amount' => $amount,
      'billing_type' => $type,
    ];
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
   * The expected read row of a worklog.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function row(Worklog $entry, BbTicketInterface $ticket, string $description, string $date, int $seconds): array {
    return [
      'worklog' => $entry->uuid(),
      'date' => $date,
      'ticket' => $ticket->getIdentifier(),
      'ticket_title' => $ticket->getTitle(),
      'description' => $description,
      'seconds' => $seconds,
    ];
  }

  /**
   * The ticket summary in identifier order, which the test cannot predict.
   *
   * @param list<array<string, mixed>> $tickets
   *   The summary.
   *
   * @return list<array<string, mixed>>
   *   Sorted.
   */
  private function sortedTickets(array $tickets): array {
    usort($tickets, static fn(array $a, array $b): int => strcmp($a['title'], $b['title']));
    return $tickets;
  }

}
