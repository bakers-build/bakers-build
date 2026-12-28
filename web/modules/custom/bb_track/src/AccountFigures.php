<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_track\Entity\Account;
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
   *   current month, whatever the budget counts. total and each part hold budget,
   *   recorded_seconds, recorded_amount, remaining, ready_seconds and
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
   * @return list<array{ticket: int, month: string, ready: bool, billable: bool, seconds: int}>
   *   Sums per ticket, day and billing status.
   */
  private function time(Account $account): array {
    /** @var list<array<string, string|null>> $result */
    $result = $this->entities->getStorage('bb_track_worklog')->getAggregateQuery()->accessCheck(FALSE)
      ->condition('account_id', $account->id())
      ->condition('state', BillingReport::STATES, 'IN')
      ->condition('voided', 1, '<>')
      ->groupBy('ticket_id')
      ->groupBy('work_date')
      ->groupBy('billing_status')
      ->aggregate('duration_seconds', 'SUM')
      ->execute();
    return array_map(static fn (array $row): array => [
      'ticket' => (int) $row['ticket_id'],
      'month' => substr((string) $row['work_date'], 0, 7),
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
