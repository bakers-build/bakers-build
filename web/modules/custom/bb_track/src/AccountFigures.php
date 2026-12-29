<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Statistics\BillingReport;

/**
 * Budget, recorded, remaining and ready to bill of a billing account.
 *
 * The one calculator: screens and tools read these values and do not
 * calculate them again. Money in cents, time in seconds; unknown money, for
 * lack of a rate, is NULL and never 0.
 */
final class AccountFigures {

  /**
   * Constructs the figures service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountFees $fees,
  ) {}

  /**
   * The account's figures, in total and per fee.
   *
   * Callers check access: every value but the hours is a price.
   *
   * @return array{unit: ?string, rate: ?int, month_seconds: int, total: array<string, ?int>, parts: list<array<string, mixed>>}
   *   unit says what budget and remaining count: hours (seconds), amount
   *   (cents) or NULL without a budget. month_seconds is the time of the
   *   current month, whatever the budget counts. total and each part hold
   *   budget, recorded_seconds, recorded_amount, remaining, ready_seconds and
   *   ready_amount; a part also what AccountFees::fees() says and its key.
   */
  public function read(Account $account): array {
    $type = (string) $account->get('billing_type')->value;
    $rate = $type === 'non_billable' ? NULL : self::cents($account->get('hourly_rate')->value);
    $rows = $this->time($account);
    $figures = $type === 'fixed_fee' ? $this->fixedFee($account, $rate, $rows) : $this->hourly($account, $type, $rate, $rows);
    return $figures + ['month_seconds' => self::seconds($rows, 'month', $this->fees->currentMonth())];
  }

  /**
   * What the account's own page shows on top of read().
   *
   * Callers check access: it names people and prices.
   *
   * @return array<string, mixed>
   *   read(), without a budget while a fixed fee has no fee yet, its total and
   *   parts with remaining_percent, used_percent,
   *   budget_seconds and budget_amount, and:
   *   - today: the current day in the site time zone.
   *   - current: the figures of the current month for a monthly fee, NULL when
   *     that month has no fee; else total.
   *   - recorded: seconds and amount of all time, also under a monthly reset.
   *   - other: seconds and amount of time that belongs to no listed fee.
   *   - started: the first recorded day, or NULL.
   *   - tickets: how many tickets have recorded time.
   *   - months: newest first, for accounts without a fee.
   *   - people: seconds, amount and percent of the time, largest first.
   *   - course: unit, limit and points from 0 to today; NULL for a monthly fee
   *     and non-billable time.
   *   - fee: cents of the single fee or the fee per month, or NULL.
   *   - term: number and amount of a monthly fee's months, or NULL.
   *   - billed: cents on billed sheets, NULL when one has no amount.
   *   - last_sheet: number and period of the newest sheet, or NULL.
   */
  public function detail(Account $account): array {
    $read = $this->budgeted($account);
    $rate = $read['rate'];
    $fixed = $account->get('billing_type')->value === 'fixed_fee';
    // As in read(): a fee measures all its time, a rate only billable time.
    $rows = array_map(
      static fn (array $row): array => ['priced' => $fixed || $row['billable'] ? $row['seconds'] : 0] + $row,
      $this->time($account),
    );
    usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date']);
    $sheets = $this->sheets($account);
    $total = self::compared($read['total'], $read['unit'], $rate);
    $parts = array_map(static fn (array $part): array => self::compared($part, 'amount', $rate), $read['parts']);
    $monthly = AccountValidation::feeKind($account) === 'monthly';
    $recorded = AccountHistory::sums($rows, $rate);
    $other = $fixed ? $recorded['seconds'] - array_sum(array_column($parts, 'recorded_seconds')) : 0;
    $users = $this->entities->getStorage('user')->loadMultiple(array_unique(array_column($rows, 'uid')));
    return [
      'today' => $this->fees->today(),
      'total' => $total,
      'parts' => $parts,
      'current' => $monthly
        ? array_column($parts, NULL, 'key')['month:' . $this->fees->currentMonth()] ?? NULL
        : $total,
      'recorded' => $recorded,
      'other' => ['seconds' => $other, 'amount' => self::cost($other, $rate)],
      'started' => $rows[0]['date'] ?? NULL,
      'tickets' => count(array_unique(array_filter(array_column($rows, 'ticket')))),
      'months' => $fixed ? [] : AccountHistory::months($rows, $sheets, $rate, $read['unit'] === 'hours' ? $read['total']['budget'] : NULL),
      'people' => AccountHistory::people($rows, $users, $rate),
      'course' => $monthly || $account->get('billing_type')->value === 'non_billable' ? NULL : $this->course($account, $rows, $read),
      'fee' => self::cents($account->get('fixed_fee')->value),
      'term' => $monthly ? self::term($account) : NULL,
      'billed' => AccountHistory::billed($sheets),
      'last_sheet' => AccountHistory::lastSheet($sheets),
    ] + $read;
  }

  /**
   * The figures of read(), where no fee yet is no budget and not one of 0.
   *
   * @return array<string, mixed>
   *   The figures.
   */
  private function budgeted(Account $account): array {
    $read = $this->read($account);
    if ($account->get('billing_type')->value === 'fixed_fee' && $read['parts'] === []) {
      $read['total']['budget'] = $read['total']['remaining'] = NULL;
    }
    return $read;
  }

  /**
   * Figures with the budget in both units and the remaining share.
   *
   * @param array<string, mixed> $figures
   *   A total or part of read().
   * @param string|null $unit
   *   What its budget counts.
   * @param int|null $rate
   *   Cents per hour.
   *
   * @return array<string, mixed>
   *   The figures.
   */
  private static function compared(array $figures, ?string $unit, ?int $rate): array {
    $budget = $figures['budget'];
    $remaining = $figures['remaining'];
    return $figures + [
      'budget_seconds' => $unit === 'hours' ? $budget : ($budget && $rate ? (int) round($budget * 3600 / $rate) : NULL),
      'budget_amount' => $unit === 'hours' ? self::cost((int) $budget, $rate) : $budget,
      'remaining_percent' => $budget && $remaining !== NULL ? (float) ($remaining * 100 / $budget) : NULL,
      'used_percent' => $budget && $remaining !== NULL ? (float) (($budget - $remaining) * 100 / $budget) : NULL,
    ];
  }

  /**
   * The course, of the current month alone under a monthly reset.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param list<array<string, mixed>> $rows
   *   The rows by date.
   * @param array<string, mixed> $read
   *   The figures of read().
   *
   * @return array{unit: string, limit: ?int, points: list<array{date: string, value: int}>}
   *   The course.
   */
  private function course(Account $account, array $rows, array $read): array {
    $start = NULL;
    if ($account->get('billing_type')->value !== 'fixed_fee' && $account->get('budget_resets_monthly')->value) {
      $month = $this->fees->currentMonth();
      $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['month'] === $month));
      $start = $month . '-01';
    }
    return AccountHistory::course($rows, $read, $this->fees->today(), $start);
  }

  /**
   * A monthly fee's agreed months, NULL while it is open-ended.
   *
   * @return array{months: int, amount: int}|null
   *   Their number and the fees together.
   */
  private static function term(Account $account): ?array {
    if ($account->get('month_last')->isEmpty()) {
      return NULL;
    }
    [$first, $last] = array_map(static function (string $field) use ($account): int {
      [$year, $month] = explode('-', (string) $account->get($field)->value);
      return (int) $year * 12 + (int) $month;
    }, ['month_first', 'month_last']);
    $months = $last - $first + 1;
    return ['months' => $months, 'amount' => $months * (int) self::cents($account->get('fixed_fee')->value)];
  }

  /**
   * The account's draft and billed sheets by id, oldest first.
   *
   * @return array<int, \Drupal\bb_track\Entity\BillingSheet>
   *   The sheets.
   */
  private function sheets(Account $account): array {
    $storage = $this->entities->getStorage('bb_track_billing_sheet');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('account_id', $account->id())
      ->condition('state', ['draft', 'billed'], 'IN')->sort('id')->execute();
    return array_filter($storage->loadMultiple($ids), static fn ($sheet): bool => $sheet instanceof BillingSheet);
  }

  /**
   * A two-decimal amount in cents.
   */
  public static function cents(?string $value): ?int {
    return $value === NULL || $value === '' ? NULL : (int) round((float) $value * 100);
  }

  /**
   * What the seconds cost at a rate in cents per hour, NULL without a rate.
   */
  public static function cost(int $seconds, ?int $rate): ?int {
    return $rate === NULL ? NULL : (int) round($rate * $seconds / 3600);
  }

  /**
   * Time & Materials and Non-Billable: an optional budget, no parts.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param string $type
   *   Its billing type.
   * @param int|null $rate
   *   Its rate in cents.
   * @param list<array{ticket: int, month: string, ready: bool, billable: bool, seconds: int}> $rows
   *   Rows of time().
   *
   * @return array{unit: ?string, rate: ?int, total: array<string, ?int>, parts: list<array<string, mixed>>}
   *   The figures.
   */
  private function hourly(Account $account, string $type, ?int $rate, array $rows): array {
    $kind = $account->get('budget_kind')->value;
    $unit = in_array($kind, ['hours', 'amount'], TRUE) ? $kind : NULL;
    $budget = self::budget($unit, $account->get('budget_value')->value);
    $ready = $type === 'non_billable' ? 0 : self::seconds($rows, 'ready', TRUE);
    // A budget of the month is compared with that month's time only.
    $month = $this->fees->currentMonth();
    $counted = $account->get('budget_resets_monthly')->value
      ? array_values(array_filter($rows, static fn (array $row): bool => $row['month'] === $month))
      : $rows;
    $recorded = array_sum(array_column($counted, 'seconds'));
    // Non-billable time uses hours, but no money.
    $amount = self::cost(self::seconds($counted, 'billable', TRUE), $rate);
    $used = $unit === 'hours' ? $recorded : $amount;
    return [
      'unit' => $unit,
      'rate' => $rate,
      'total' => [
        'budget' => $budget,
        'recorded_seconds' => $recorded,
        'recorded_amount' => $amount,
        'remaining' => $budget === NULL || $used === NULL ? NULL : $budget - $used,
        'ready_seconds' => $ready,
        'ready_amount' => $type === 'non_billable' ? 0 : self::cost($ready, $rate),
      ],
      'parts' => [],
    ];
  }

  /**
   * The budget value in seconds or cents, NULL without a unit.
   */
  private static function budget(?string $unit, ?string $value): ?int {
    return match ($unit) {
      'hours' => (int) round((float) $value * 3600),
      'amount' => self::cents($value),
      default => NULL,
    };
  }

  /**
   * The seconds of the rows with this value.
   *
   * @param list<array<string, mixed>> $rows
   *   Rows of time().
   * @param string $key
   *   The row key to compare.
   * @param mixed $value
   *   Its value.
   */
  private static function seconds(array $rows, string $key, mixed $value): int {
    return array_sum(array_column(array_filter($rows, static fn (array $row): bool => $row[$key] === $value), 'seconds'));
  }

  /**
   * Fixed fee: the fees are the budget, the rate only measures their use.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param int|null $rate
   *   Its rate in cents.
   * @param list<array{ticket: int, month: string, ready: bool, billable: bool, seconds: int}> $rows
   *   Rows of time().
   *
   * @return array{unit: ?string, rate: ?int, total: array<string, ?int>, parts: list<array<string, mixed>>}
   *   The figures.
   */
  private function fixedFee(Account $account, ?int $rate, array $rows): array {
    $kind = AccountValidation::feeKind($account);
    $milestones = $kind === 'milestones' ? $this->milestones(array_column($rows, 'ticket')) : [];
    $recorded = [];
    foreach ($rows as $row) {
      $key = match ($kind) {
        'milestones' => 'milestone:' . ($milestones[$row['ticket']] ?? ''),
        'monthly' => 'month:' . $row['month'],
        default => 'single',
      };
      $recorded[$key] = ($recorded[$key] ?? 0) + $row['seconds'];
    }
    $parts = [];
    $budget = $ready = 0;
    foreach ($this->fees->fees($account) as $key => $fee) {
      $due = $fee['due'] && ($fee['sheet']['state'] ?? NULL) !== 'billed' ? $fee['amount'] : 0;
      $parts[] = ['key' => $key] + self::measured($fee['amount'], $recorded[$key] ?? 0, $rate, $due) + $fee;
      $budget += $fee['amount'];
      $ready += $due;
    }
    return [
      'unit' => 'amount',
      'rate' => $rate,
      'total' => self::measured($budget, array_sum($recorded), $rate, $ready),
      'parts' => $parts,
    ];
  }

  /**
   * A fee against the time recorded for it, which itself is never billed.
   *
   * @return array<string, ?int>
   *   The figures.
   */
  private static function measured(int $budget, int $seconds, ?int $rate, int $ready): array {
    $amount = self::cost($seconds, $rate);
    return [
      'budget' => $budget,
      'recorded_seconds' => $seconds,
      'recorded_amount' => $amount,
      'remaining' => $amount === NULL ? NULL : $budget - $amount,
      'ready_seconds' => 0,
      'ready_amount' => $ready,
    ];
  }

  /**
   * The account's recorded and approved, not voided time.
   *
   * @return list<array{ticket: int, uid: int, sheet: int, date: string, month: string, status: string, ready: bool, billable: bool, seconds: int}>
   *   Sums per ticket, person, sheet, day and billing status.
   */
  private function time(Account $account): array {
    /** @var list<array<string, string|null>> $result */
    $result = $this->entities->getStorage('bb_track_worklog')->getAggregateQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('state', BillingReport::STATES, 'IN')
      ->condition('voided', 1, '<>')
      ->groupBy('ticket_id')
      ->groupBy('owner_user_id')
      ->groupBy('billing_sheet_id')
      ->groupBy('work_date')
      ->groupBy('billing_status')
      ->aggregate('duration_seconds', 'SUM')
      ->execute();
    return array_map(static fn (array $row): array => [
      'ticket' => (int) $row['ticket_id'],
      'uid' => (int) $row['owner_user_id'],
      'sheet' => (int) $row['billing_sheet_id'],
      'date' => (string) $row['work_date'],
      'month' => substr((string) $row['work_date'], 0, 7),
      'status' => (string) $row['billing_status'],
      'ready' => !in_array($row['billing_status'], ['billed', 'non_billable'], TRUE),
      'billable' => $row['billing_status'] !== 'non_billable',
      'seconds' => (int) $row['duration_seconds_sum'],
    ], $result);
  }

  /**
   * The milestone each ticket works towards, its own or an ancestor's.
   *
   * @param list<int> $tickets
   *   Ticket ids.
   *
   * @return array<int, string|null>
   *   Milestone UUIDs by ticket id.
   */
  private function milestones(array $tickets): array {
    return array_map(
      static fn ($ticket): ?string => $ticket instanceof BbTicketInterface ? $ticket->getMilestone()?->uuid() : NULL,
      $this->entities->getStorage('bb_ticket')->loadMultiple(array_filter(array_unique($tickets))),
    );
  }

}
