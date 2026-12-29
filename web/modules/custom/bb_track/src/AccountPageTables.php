<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\bb_core\Time\BbDate;

/**
 * The months, fees and people of the billing account page as tables.
 *
 * It lays out AccountFigures::detail() and calculates nothing.
 */
final class AccountPageTables {

  use StringTranslationTrait;

  /**
   * Constructs the tables.
   */
  public function __construct(private readonly BbDate $dates) {}

  /**
   * The months of an account without a fee, newest first, and their total.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param bool $billable
   *   Whether the account is billed; else a month shows its budget share.
   *
   * @return array<string, mixed>
   *   The table component.
   */
  public function months(array $detail, bool $billable): array {
    $rows = array_map(fn (array $month): array => [
      'name' => self::text(AccountFormat::day($month['month'], 'F Y'), 'strong'),
      'hours' => self::text(AccountFormat::hours($month['seconds'])),
    ] + ($billable ? [
      'amount' => self::text(AccountFormat::money($month['amount'])),
      'status' => self::badge($this->monthStatus($month)),
    ] : [
      'share' => self::text($this->share($month['budget_percent']), 'faint'),
    ]), $detail['months']);
    if ($rows !== []) {
      $rows[] = [
        'name' => self::text((string) $this->t('Total'), 'strong'),
        'hours' => self::text(AccountFormat::hours($detail['recorded']['seconds']), 'strong'),
      ] + ($billable
        ? ['amount' => self::text(AccountFormat::money($detail['recorded']['amount']), 'strong')]
        : ['share' => self::text($this->share($detail['total']['used_percent']), 'strong')]);
    }
    $columns = ['name' => $this->t('Month'), 'hours' => $this->t('Hours')] + ($billable
      ? ['amount' => $this->t('Amount'), 'status' => $this->t('Status')]
      : ['share' => $this->t('Of budget')]);
    return self::table($columns, $rows, ['hours', 'amount', 'status', 'share']);
  }

  /**
   * The fees of a fixed-fee account; an open one leaves room for Release.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   * @param string $kind
   *   The fee kind.
   * @param bool $active
   *   Whether fees can be released.
   *
   * @return array<string, mixed>
   *   The table component; its rows are keyed by fee key.
   */
  public function fees(array $detail, string $kind, bool $active): array {
    $rows = [];
    foreach ($kind === 'monthly' ? array_reverse($detail['parts']) : $detail['parts'] as $part) {
      $status = $this->feeStatus($part, $kind);
      $rows[$part['key']] = [
        'name' => $this->feeName($part, $kind),
        'planned' => self::text($this->planned($part, $kind)),
        'fee' => self::text(AccountFormat::money($part['amount'])),
        'recorded' => self::recorded($part['recorded_seconds'], $part['recorded_amount']),
        'remaining' => self::remaining($part),
        'status' => match (TRUE) {
          $status !== NULL => self::badge($status),
          $active => ['kind' => 'rendered'],
          default => self::badge((string) $this->t('Not released')),
        },
      ];
    }
    if ($detail['other']['seconds'] > 0) {
      $rows['other'] = [
        'name' => self::text((string) ($kind === 'monthly' ? $this->t('Outside the fee months') : $this->t('No milestone')), 'strong'),
        'recorded' => self::recorded($detail['other']['seconds'], $detail['other']['amount']),
      ];
    }
    if ($kind !== 'single') {
      $total = $detail['total'];
      $rows['total'] = [
        'name' => self::text((string) $this->t('Total'), 'strong'),
        'fee' => self::text(AccountFormat::money($total['budget']), 'strong'),
        'recorded' => self::recorded($total['recorded_seconds'], $total['recorded_amount'], 'strong'),
        'remaining' => self::text(AccountFormat::money($total['remaining']), $total['remaining'] < 0 ? 'critical' : 'strong'),
      ];
    }
    return self::table([
      'name' => match ($kind) {
        'monthly' => $this->t('Month'),
        'milestones' => $this->t('Milestone'),
        default => $this->t('Payment'),
      },
      'planned' => $kind === 'monthly' ? $this->t('Billable from') : $this->t('Planned'),
      'fee' => $this->t('Fee'),
      'recorded' => $this->t('Recorded'),
      'remaining' => $this->t('Remaining'),
      'status' => $this->t('Status'),
    ], $rows, ['fee', 'recorded', 'remaining', 'status']);
  }

  /**
   * Who recorded how much, largest first.
   *
   * @param array<string, mixed> $detail
   *   The figures.
   *
   * @return array<string, mixed>
   *   The table component.
   */
  public function people(array $detail): array {
    return self::table([
      'person' => $this->t('Person'),
      'recorded' => $this->t('Recorded'),
      'share' => $this->t('Share'),
    ], array_map(fn (array $person): array => [
      'person' => self::text($person['name'] ?? (string) $this->t('Deleted user'), 'strong'),
      'recorded' => self::recorded($person['seconds'], $person['amount']),
      'share' => self::text(AccountFormat::percent($person['percent'])),
    ], $detail['people']), ['recorded', 'share']);
  }

  /**
   * The status of a fee in words, NULL while it waits for its release.
   *
   * @param array<string, mixed> $part
   *   A part of the figures.
   * @param string $kind
   *   The fee kind.
   */
  public function feeStatus(array $part, string $kind): ?string {
    return match (TRUE) {
      $part['sheet'] !== NULL => $this->onSheets($part['sheet']['state'], [$part['sheet']['number']]),
      $kind === 'monthly' => (string) ($part['due'] ? $this->t('Ready to bill') : $this->t('Running')),
      $part['released'] !== NULL => (string) $this->t('Released @date', ['@date' => $this->dates->date($part['released'])]),
      default => NULL,
    };
  }

  /**
   * The billing status of a month without a fee.
   *
   * @param array<string, mixed> $month
   *   A month of the figures.
   */
  private function monthStatus(array $month): string {
    return match ($month['status']) {
      'open' => (string) $this->t('Open'),
      'non_billable' => (string) $this->t('Non-billable'),
      default => $this->onSheets($month['status'], $month['sheets']),
    };
  }

  /**
   * Draft or billed, with the sheet numbers.
   *
   * @param string $state
   *   The sheets' state.
   * @param list<string> $numbers
   *   Their numbers.
   */
  private function onSheets(string $state, array $numbers): string {
    $word = $state === 'billed' ? $this->t('Billed') : $this->t('Draft');
    return $word . ' · ' . implode(', ', $numbers);
  }

  /**
   * The cell naming a fee.
   *
   * @param array<string, mixed> $part
   *   A part of the figures.
   * @param string $kind
   *   The fee kind.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private function feeName(array $part, string $kind): array {
    if ($kind === 'single') {
      return self::stack((string) $this->t('Project fee'), (string) $this->t('Billed once as a whole'), 'strong');
    }
    if ($kind === 'milestones') {
      return self::text($part['label'], 'strong');
    }
    $month = AccountFormat::day($part['label'], 'F Y');
    return $part['due'] ? self::text($month, 'strong') : self::stack($month, (string) $this->t('Current month'), 'strong');
  }

  /**
   * When a fee is planned, or from when its month is billable.
   *
   * @param array<string, mixed> $part
   *   A part of the figures.
   * @param string $kind
   *   The fee kind.
   */
  private function planned(array $part, string $kind): string {
    if ($kind === 'monthly') {
      return self::billableFrom($part['label']);
    }
    return $part['planned'] ? AccountFormat::day($part['planned']) : AccountFormat::UNKNOWN;
  }

  /**
   * The first day after a month (YYYY-MM).
   */
  public static function billableFrom(string $month): string {
    return (new \DateTimeImmutable($month . '-01'))->modify('+1 month')->format('j M Y');
  }

  /**
   * A budget share, unknown without a budget in hours.
   */
  private function share(?float $percent): string {
    return $percent === NULL ? AccountFormat::UNKNOWN : AccountFormat::percent($percent);
  }

  /**
   * Recorded money over its hours; only hours without a rate.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function recorded(int $seconds, ?int $amount, ?string $emphasis = NULL): array {
    return match (TRUE) {
      $seconds === 0 => self::text(AccountFormat::UNKNOWN, $emphasis),
      $amount === NULL => self::text(AccountFormat::hours($seconds), $emphasis),
      default => self::stack(AccountFormat::money($amount), AccountFormat::hours($seconds), $emphasis),
    };
  }

  /**
   * What is left of a fee, critical once its time costs more.
   *
   * @param array<string, mixed> $part
   *   A part of the figures.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function remaining(array $part): array {
    $money = AccountFormat::money($part['remaining']);
    if ($part['remaining_percent'] === NULL || $part['recorded_seconds'] === 0) {
      return self::text($money);
    }
    return $part['remaining'] < 0
      ? self::stack($money, AccountFormat::left($part['remaining_percent']), 'critical', 'critical')
      : self::stack($money, AccountFormat::left($part['remaining_percent']));
  }

  /**
   * A text cell.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function text(string $value, ?string $emphasis = NULL): array {
    return ['kind' => 'text', 'value' => $value] + ($emphasis === NULL ? [] : ['emphasis' => $emphasis]);
  }

  /**
   * Two lines, the second one quiet.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function stack(string $first, string $second, ?string $emphasis = NULL, string $quiet = 'faint'): array {
    return ['kind' => 'stack', 'lines' => [[self::text($first, $emphasis)], [self::text($second, $quiet)]]];
  }

  /**
   * A status cell.
   *
   * @return array<string, mixed>
   *   The cell.
   */
  private static function badge(string $label): array {
    return ['kind' => 'badge', 'label' => $label, 'tone' => 'neutral'];
  }

  /**
   * A table whose first column names its rows.
   *
   * @param array<string, \Stringable> $columns
   *   Labels by column key.
   * @param array<array-key, array<string, mixed>> $rows
   *   Cells by column key.
   * @param list<string> $numeric
   *   Keys of the right-aligned columns.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private static function table(array $columns, array $rows, array $numeric): array {
    $set = [];
    foreach ($columns as $key => $label) {
      $set[] = ['key' => $key, 'label' => (string) $label]
        + ($set === [] ? ['row_header' => TRUE] : [])
        + (in_array($key, $numeric, TRUE) ? ['num' => TRUE] : []);
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:table',
      '#props' => [
        'stack' => TRUE,
        'columns' => $set,
        'rows' => array_map(static fn (array $cells): array => ['cells' => $cells], $rows),
      ],
    ];
  }

}
