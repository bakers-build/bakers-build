<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\bb_track\Entity\BillingSheet;
use Drupal\user\UserInterface;

/**
 * Months, people and course of an account, for AccountFigures::detail().
 *
 * Works on its rows: seconds per day, person, sheet and billing status, with
 * the seconds that count as money in `priced`.
 */
final class AccountHistory {

  /**
   * More recorded days than this draw the course per week.
   */
  private const int COURSE_DAYS = 31;

  /**
   * How finished a month's billing is; it shows its least finished time.
   */
  private const array PROGRESS = ['open', 'draft', 'billed', 'non_billable'];

  /**
   * Seconds and cost of rows of time() with their priced seconds.
   *
   * @param list<array<string, mixed>> $rows
   *   The rows.
   * @param int|null $rate
   *   Cents per hour.
   *
   * @return array{seconds: int, amount: ?int}
   *   The sums.
   */
  public static function sums(array $rows, ?int $rate): array {
    return [
      'seconds' => array_sum(array_column($rows, 'seconds')),
      'amount' => AccountFigures::cost(array_sum(array_column($rows, 'priced')), $rate),
    ];
  }

  /**
   * Time and billing status per month, newest first.
   *
   * @param list<array<string, mixed>> $rows
   *   The rows by date.
   * @param array<int, \Drupal\bb_track\Entity\BillingSheet> $sheets
   *   The account's sheets by id.
   * @param int|null $rate
   *   Cents per hour.
   * @param int|null $budget
   *   The budget in seconds.
   *
   * @return list<array{month: string, seconds: int, amount: ?int, budget_percent: ?float, status: string, sheets: list<string>}>
   *   The months; sheets are the numbers behind a draft or billed status.
   */
  public static function months(array $rows, array $sheets, ?int $rate, ?int $budget): array {
    $grouped = [];
    foreach ($rows as $row) {
      $grouped[$row['month']][] = $row;
    }
    $months = [];
    foreach (array_reverse($grouped, TRUE) as $month => $entries) {
      $status = current(array_intersect(self::PROGRESS, array_column($entries, 'status')));
      $on = array_column(array_filter($entries, static fn (array $row): bool => $row['status'] === $status), 'sheet', 'sheet');
      $sums = self::sums($entries, $rate);
      $months[] = ['month' => (string) $month] + $sums + [
        'budget_percent' => $budget ? (float) ($sums['seconds'] * 100 / $budget) : NULL,
        'status' => (string) $status,
        'sheets' => array_values(array_map(
          static fn (BillingSheet $sheet): string => (string) $sheet->get('number')->value,
          array_intersect_key($sheets, $on),
        )),
      ];
    }
    return $months;
  }

  /**
   * Time per person, largest first.
   *
   * @param list<array<string, mixed>> $rows
   *   The rows.
   * @param array<int, \Drupal\Core\Entity\EntityInterface> $users
   *   Their users by id.
   * @param int|null $rate
   *   Cents per hour.
   *
   * @return list<array{uid: int, name: ?string, seconds: int, amount: ?int, percent: float}>
   *   The people; name is NULL for a deleted user.
   */
  public static function people(array $rows, array $users, ?int $rate): array {
    $grouped = [];
    foreach ($rows as $row) {
      $grouped[$row['uid']][] = $row;
    }
    $total = array_sum(array_column($rows, 'seconds'));
    $people = [];
    foreach ($grouped as $uid => $entries) {
      $user = $users[$uid] ?? NULL;
      $sums = self::sums($entries, $rate);
      $people[] = [
        'uid' => $uid,
        'name' => $user instanceof UserInterface ? (string) $user->getDisplayName() : NULL,
      ] + $sums + [
        'percent' => $total ? (float) ($sums['seconds'] * 100 / $total) : 0.0,
      ];
    }
    usort($people, static fn (array $a, array $b): int => [$b['seconds'], $a['name']] <=> [$a['seconds'], $b['name']]);
    return $people;
  }

  /**
   * The running total of the time compared with the budget.
   *
   * @param list<array<string, mixed>> $rows
   *   The rows by date.
   * @param array<string, mixed> $read
   *   The figures of AccountFigures::read().
   * @param string $today
   *   The current day.
   * @param string|null $start
   *   The day the line starts, NULL for the first recorded one.
   *
   * @return array{unit: string, limit: ?int, points: list<array{date: string, value: int}>}
   *   Seconds or cents; limit is the budget when it counts the same unit.
   */
  public static function course(array $rows, array $read, string $today, ?string $start): array {
    $unit = $read['unit'] === 'hours' || $read['rate'] === NULL ? 'hours' : 'amount';
    $points = $rows === [] ? [] : [['date' => $start ?? $rows[0]['date'], 'value' => 0]];
    foreach (self::running($rows, $unit === 'hours' ? 'seconds' : 'priced', $today) as $date => $seconds) {
      $points[] = [
        'date' => $date,
        'value' => $unit === 'hours' ? $seconds : (int) AccountFigures::cost($seconds, $read['rate']),
      ];
    }
    return ['unit' => $unit, 'limit' => $read['unit'] === $unit ? $read['total']['budget'] : NULL, 'points' => $points];
  }

  /**
   * The sum reached on each recorded day, or per week, and today.
   *
   * @param list<array<string, mixed>> $rows
   *   The rows by date.
   * @param string $key
   *   Which seconds to add up.
   * @param string $today
   *   The current day.
   *
   * @return array<string, int>
   *   Seconds by day.
   */
  private static function running(array $rows, string $key, string $today): array {
    if ($rows === []) {
      return [];
    }
    // Time can be recorded for a day still to come.
    $end = max($today, end($rows)['date']);
    $weekly = count(array_unique(array_column($rows, 'date'))) > self::COURSE_DAYS;
    $sum = 0;
    $sums = [];
    foreach ($rows as $row) {
      $sum += $row[$key];
      $day = $weekly ? (new \DateTimeImmutable($row['date']))->modify('sunday this week')->format('Y-m-d') : $row['date'];
      $sums[min($end, $day)] = $sum;
    }
    $sums[$end] = $sum;
    return $sums;
  }

  /**
   * Number and period of the newest sheet.
   *
   * @param array<int, \Drupal\bb_track\Entity\BillingSheet> $sheets
   *   The account's sheets, oldest first.
   *
   * @return array{number: string, from: string, to: string}|null
   *   NULL without a sheet.
   */
  public static function lastSheet(array $sheets): ?array {
    $sheet = end($sheets);
    return $sheet === FALSE ? NULL : [
      'number' => (string) $sheet->get('number')->value,
      'from' => (string) $sheet->get('period_from')->value,
      'to' => (string) $sheet->get('period_to')->value,
    ];
  }

  /**
   * What the billed sheets came to when they were billed.
   *
   * @param array<int, \Drupal\bb_track\Entity\BillingSheet> $sheets
   *   The account's sheets.
   */
  public static function billed(array $sheets): ?int {
    $billed = 0;
    foreach ($sheets as $sheet) {
      if ($sheet->get('state')->value !== 'billed') {
        continue;
      }
      $amount = json_decode((string) $sheet->get('snapshot')->value, TRUE)['totals']['amount'] ?? NULL;
      if ($amount === NULL) {
        return NULL;
      }
      $billed += $amount;
    }
    return $billed;
  }

}
