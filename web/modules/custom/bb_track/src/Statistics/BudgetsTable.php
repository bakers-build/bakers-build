<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\bb_track\AccountFigures;
use Drupal\bb_track\AccountValidation;
use Drupal\bb_track\Entity\Account;

/**
 * Turns the accounts of Budgets into table rows grouped by customer.
 *
 * Money shows whole euros and keeps its cents for hover and focus. Red marks
 * an exceeded budget and nothing else.
 */
final class BudgetsTable {

  /**
   * The billing types as the tab names them.
   */
  public const array TYPES = [
    'time_material' => 'Time & materials',
    'fixed_fee' => 'Fixed fee',
    'non_billable' => 'Non-billable',
  ];

  /**
   * The fee kinds as the tab names them.
   */
  public const array KINDS = ['single' => 'Single', 'milestones' => 'Milestones', 'monthly' => 'Monthly'];

  private const array UNKNOWN = ['kind' => 'text', 'value' => 'Unknown', 'emphasis' => 'faint'];

  private const array NONE = ['kind' => 'text', 'value' => '—', 'emphasis' => 'faint'];

  /**
   * Builds the table props.
   *
   * @param array<string, mixed> $read
   *   What Budgets::read() returned.
   * @param string $current
   *   The current month, YYYY-MM.
   * @param callable(\Drupal\bb_track\Entity\Account): array<string, mixed> $create
   *   The url and hx values of an account's "Create sheet" link.
   *
   * @return array<string, mixed>
   *   The `bb_theme:table` props.
   */
  public static function build(array $read, string $current, callable $create): array {
    $rows = [];
    $group = NULL;
    foreach ($read['rows'] as $row) {
      if ($row['group']->id() !== $group) {
        $group = $row['group']->id();
        $rows[] = ['group' => (string) $row['group']->label()];
      }
      $link = $row['proposal'] === NULL ? NULL : [
        'kind' => 'link',
        'value' => 'Create sheet',
        'aria_label' => 'Create sheet for ' . $row['account']->label(),
      ] + $create($row['account']);
      $rows[] = [
        'cells' => [
          'account' => self::account($row['account'], $row['figures']),
          'ready' => self::ready($row['ready'], $row['note'], $link),
        ] + self::amounts($row, $current),
      ];
    }
    $total = [['kind' => 'text', 'value' => 'Total ready to bill']];
    $rows[] = [
      'cells' => [
        'account' => $read['unknown'] === 0 ? $total[0] : self::stack($total[0], [
          'kind' => 'text',
          'value' => 'without ' . ($read['unknown'] === 1 ? '1 account' : $read['unknown'] . ' accounts') . ' of unknown amount',
        ]),
        'ready' => ['emphasis' => 'strong'] + self::money($read['ready']),
      ],
    ];
    return [
      'stack' => TRUE,
      'columns' => [
        ['key' => 'account', 'label' => 'Billing account', 'row_header' => TRUE],
        ['key' => 'budget', 'label' => 'Budget', 'num' => TRUE],
        ['key' => 'recorded', 'label' => 'Recorded', 'num' => TRUE],
        ['key' => 'use', 'label' => ''],
        ['key' => 'remaining', 'label' => 'Remaining', 'num' => TRUE],
        ['key' => 'ready', 'label' => 'Ready to bill', 'num' => TRUE],
      ],
      'rows' => $rows,
    ];
  }

  /**
   * The budget, recorded, use and remaining cells of a row.
   *
   * @param array<string, mixed> $row
   *   A row of Budgets::read().
   * @param string $current
   *   The current month, YYYY-MM.
   *
   * @return array<string, array<string, mixed>>
   *   Cells by column.
   */
  public static function amounts(array $row, string $current): array {
    $shown = $row['shown'];
    if ($shown['budget'] === NULL) {
      return [
        'budget' => ['kind' => 'text', 'value' => 'No budget', 'emphasis' => 'faint'],
        'recorded' => self::stack(self::strong(self::hours($row['figures']['month_seconds'])), self::line(self::monthName($current, $current))),
        'remaining' => self::NONE,
      ];
    }
    $hours = $row['figures']['unit'] === 'hours';
    $format = $hours ? self::hours(...) : self::money(...);
    $month = $row['month'] === NULL ? NULL : self::line(self::monthName($row['month'], $current));
    $parts = $row['figures']['parts'];
    $span = match (TRUE) {
      $month !== NULL => self::line('per month'),
      str_starts_with($parts[0]['key'] ?? '', 'milestone:') => self::milestones(count($parts)),
      default => self::line('total'),
    };
    return [
      'budget' => self::stack(self::strong($format($shown['budget'])), $span),
      'recorded' => self::recorded($shown['recorded_seconds'], $shown['recorded_amount'], $hours, $month),
    ] + self::remaining($shown['budget'], $shown['remaining'], $format);
  }

  /**
   * The recorded cell in the budget's measure, over the month or the other one.
   *
   * @param int $seconds
   *   The recorded time.
   * @param int|null $cents
   *   Its worth, NULL when unknown.
   * @param bool $hours
   *   Whether the budget counts hours.
   * @param array<string, string>|null $month
   *   The month's text cell, if the budget is one month's.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function recorded(int $seconds, ?int $cents, bool $hours, ?array $month): array {
    $time = self::hours($seconds);
    $money = $cents === NULL ? NULL : self::money($cents);
    if ($hours) {
      return self::stack(self::strong($time), $month ?? $money);
    }
    return self::stack($money === NULL ? self::UNKNOWN : self::strong($money), $month ?? $time);
  }

  /**
   * The ready to bill cell: the amount, then the next step or its obstacle.
   *
   * @param int|null $cents
   *   The amount, NULL when unknown.
   * @param string|null $note
   *   The note of Budgets::read().
   * @param array<string, mixed>|null $create
   *   The "Create sheet" link cell, when something can go on a sheet.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  public static function ready(?int $cents, ?string $note, ?array $create): array {
    $amount = match ($cents) {
      NULL => self::UNKNOWN,
      0 => self::NONE,
      default => self::strong(self::money($cents)),
    };
    return self::stack($amount, $create ?? match ($note) {
      'draft' => self::line('On a draft'),
      'unreleased' => self::line('Not released'),
      default => NULL,
    });
  }

  /**
   * Cents as whole euros, with the exact amount where that hides cents.
   *
   * @return array<string, string>
   *   The cell.
   */
  public static function money(int $cents): array {
    // shortcut: EUR only, as BillingSheets; add a currency per account.
    $format = static fn (int $decimals): string => ($cents < 0 ? '−' : '') . '€' . number_format(abs($cents) / 100, $decimals);
    // Less than a euro would read as nothing.
    if ($cents !== 0 && abs($cents) < 100) {
      return self::line($format(2));
    }
    return self::line($format(0)) + ($cents % 100 === 0 ? [] : ['exact' => $format(2)]);
  }

  /**
   * The use and remaining cells against a budget.
   *
   * @param int $budget
   *   The budget, in seconds or cents.
   * @param int|null $remaining
   *   What is left, negative when exceeded, NULL when unknown.
   * @param callable(int): array<string, mixed> $format
   *   Turns a value into a text cell.
   *
   * @return array<string, array<string, mixed>>
   *   Cells by column.
   */
  private static function remaining(int $budget, ?int $remaining, callable $format): array {
    if ($remaining === NULL) {
      return ['remaining' => self::UNKNOWN];
    }
    $used = $budget - $remaining;
    if ($remaining < 0) {
      $over = self::percent(-$remaining, $budget) . 'over';
      return [
        // At most 99, so the smallest overrun still shows its red end.
        'use' => self::bar($over . ' budget', ['limit_share' => min(99, (int) round($budget / $used * 100))]),
        'remaining' => self::stack(self::critical($format($remaining)), self::critical(self::line($over))),
      ];
    }
    $share = $budget === 0 ? 0 : (int) round($used / $budget * 100);
    return [
      'use' => self::bar($share . '% of the budget used', ['share' => $share]),
      'remaining' => self::stack(self::strong($format($remaining)), $budget === 0 ? NULL : self::line(self::percent($remaining, $budget) . 'left')),
    ];
  }

  /**
   * A share of the budget as "24% ", or nothing without a budget to compare.
   */
  private static function percent(int $part, int $budget): string {
    if ($budget === 0) {
      return '';
    }
    $percent = (int) round($part / $budget * 100);
    return ($percent === 0 && $part > 0 ? '<1' : number_format($percent)) . '% ';
  }

  /**
   * The name, type and terms of an account.
   *
   * @param \Drupal\bb_track\Entity\Account $account
   *   The account.
   * @param array<string, mixed> $figures
   *   Its figures.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function account(Account $account, array $figures): array {
    $type = (string) $account->get('billing_type')->value;
    $kind = AccountValidation::feeKind($account);
    $fee = self::money((int) AccountFigures::cents($account->get('fixed_fee')->value));
    $terms = match (TRUE) {
      $type === 'non_billable' => self::line('hours only'),
      $kind === 'single' => $fee,
      $kind === 'monthly' => self::suffixed($fee, '/month'),
      $kind === 'milestones' => self::milestones(count($figures['parts'])),
      $figures['rate'] === NULL => self::line('No rate'),
      default => self::suffixed(self::money($figures['rate']), '/h'),
    };
    return [
      'kind' => 'stack',
      'lines' => [
        [self::strong(self::line((string) $account->label()))],
        [
          [
            'kind' => 'badge',
            'label' => self::TYPES[$type] . ($kind === NULL ? '' : ' · ' . self::KINDS[$kind]),
            'outlined' => TRUE,
          ],
          ['emphasis' => 'faint'] + $terms,
        ],
      ],
    ];
  }

  /**
   * The number of milestones.
   *
   * @return array<string, string>
   *   The cell.
   */
  private static function milestones(int $count): array {
    return self::line($count === 1 ? '1 milestone' : $count . ' milestones');
  }

  /**
   * A money cell per hour or month.
   *
   * @param array<string, string> $money
   *   A cell of money().
   * @param string $suffix
   *   What follows the amount.
   *
   * @return array<string, string>
   *   The cell; a rate shows its cents at once, since they are its terms.
   */
  private static function suffixed(array $money, string $suffix): array {
    return self::line(($money['exact'] ?? $money['value']) . $suffix);
  }

  /**
   * A month as "December", with its year when that is not the current one.
   */
  private static function monthName(string $month, string $current): string {
    return (new \DateTimeImmutable($month . '-01'))->format(substr($month, 0, 4) === substr($current, 0, 4) ? 'F' : 'F Y');
  }

  /**
   * Seconds as hours, one decimal below 100.
   *
   * @return array<string, string>
   *   The cell.
   */
  private static function hours(int $seconds): array {
    $hours = abs($seconds) / 3600;
    return self::line(($seconds < 0 ? '−' : '') . number_format($hours, $seconds === 0 || $hours >= 100 ? 0 : 1) . ' h');
  }

  /**
   * The usage bar; its words are for assistive technology.
   *
   * @param string $label
   *   The words.
   * @param array<string, int> $share
   *   Either `share` or `limit_share`.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function bar(string $label, array $share): array {
    return ['kind' => 'meter', 'label' => $label, 'bare' => TRUE] + $share;
  }

  /**
   * A cell of one or two lines.
   *
   * @param array<string, mixed> $first
   *   The first line's cell.
   * @param array<string, mixed>|null $second
   *   The second line's cell, if any.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function stack(array $first, ?array $second): array {
    return $second === NULL ? $first : [
      'kind' => 'stack',
      'lines' => [[$first], [$second['kind'] === 'link' ? $second : $second + ['emphasis' => 'faint']]],
    ];
  }

  /**
   * A text cell.
   *
   * @return array<string, string>
   *   The cell.
   */
  private static function line(string $value): array {
    return ['kind' => 'text', 'value' => $value];
  }

  /**
   * The cell in bold.
   *
   * @param array<string, mixed> $cell
   *   A text cell.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function strong(array $cell): array {
    return ['emphasis' => 'strong'] + $cell;
  }

  /**
   * The cell in red.
   *
   * @param array<string, mixed> $cell
   *   A text cell.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function critical(array $cell): array {
    return ['emphasis' => 'critical'] + $cell;
  }

}
