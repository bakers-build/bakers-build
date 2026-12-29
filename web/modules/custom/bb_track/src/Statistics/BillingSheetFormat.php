<?php

declare(strict_types=1);

namespace Drupal\bb_track\Statistics;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Statistics\Render\FigureFormat;

/**
 * How the billing sheet pages write money, hours, periods, states and types.
 */
final class BillingSheetFormat {

  /**
   * Cents as euros, the cents only when there are any; "—" when unknown.
   */
  public static function money(?int $cents): string {
    // shortcut: EUR only, as BillingSheets; add a currency per account.
    return $cents === NULL ? '—' : '€' . number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
  }

  /**
   * Seconds as hours with one decimal.
   */
  public static function hours(int $seconds): string {
    return FigureFormat::decimal($seconds / 3600) . "\u{a0}h";
  }

  /**
   * What the sheet covers: its fees, or its period when it has none.
   *
   * @param array<string, mixed> $read
   *   The sheet as BillingSheets::read() gives it.
   */
  public static function covers(array $read): string {
    return $read['fees'] === [] ? self::period($read['period_from'], $read['period_to']) : self::fees($read['fees']);
  }

  /**
   * The names of the fees, a monthly one by its month.
   *
   * @param list<array{key: string, label: string, amount: int}> $fees
   *   The fees.
   */
  public static function fees(array $fees): string {
    return implode(', ', array_map(
      static fn(array $fee): string => str_starts_with($fee['key'], 'month:')
        ? (new \DateTimeImmutable($fee['label'] . '-01'))->format('F Y')
        : $fee['label'],
      $fees,
    ));
  }

  /**
   * A period of days: "1 – 15 Dec 2026", "October 2026", "Aug – Oct 2026".
   */
  public static function period(string $from, string $to): string {
    $start = new \DateTimeImmutable($from);
    $end = new \DateTimeImmutable($to);
    if ($from === $to) {
      return $end->format('j M Y');
    }
    $year = $start->format('Y') === $end->format('Y');
    $month = $year && $start->format('m') === $end->format('m');
    if ($start->format('j') === '1' && $end->format('j') === $end->format('t')) {
      return $month ? $end->format('F Y') : $start->format($year ? 'M' : 'M Y') . ' – ' . $end->format('M Y');
    }
    return $start->format($month ? 'j' : ($year ? 'j M' : 'j M Y')) . ' – ' . $end->format('j M Y');
  }

  /**
   * The state as `bb_theme:badge` props; a voided one is struck through.
   *
   * @return array<string, mixed>
   *   The props.
   */
  public static function state(string $state): array {
    $label = match ($state) {
      'draft' => new TranslatableMarkup('Draft'),
      'billed' => new TranslatableMarkup('Billed'),
      'voided' => new TranslatableMarkup('Voided'),
      default => $state,
    };
    return ['label' => (string) $label, 'tone' => 'neutral', 'struck' => $state === 'voided'];
  }

  /**
   * The billing type, a fixed fee with its kind as the sheet's fees tell it.
   *
   * @param array<string, mixed> $read
   *   The sheet as BillingSheets::read() gives it.
   */
  public static function type(array $read): string {
    $key = $read['fees'][0]['key'] ?? '';
    return (string) match (TRUE) {
      $read['billing_type'] === 'non_billable' => new TranslatableMarkup('Non-billable'),
      $read['billing_type'] !== 'fixed_fee' => new TranslatableMarkup('Time & materials'),
      str_starts_with($key, 'milestone:') => new TranslatableMarkup('Fixed fee · Milestones'),
      str_starts_with($key, 'month:') => new TranslatableMarkup('Fixed fee · Monthly'),
      default => new TranslatableMarkup('Fixed fee'),
    };
  }

  /**
   * A plain `bb_theme:stat-tile`: a label, its value and a line of detail.
   *
   * @return array<string, mixed>
   *   The component render array.
   */
  public static function figure(string $label, string $value, string $detail, string $source): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:stat-tile',
      '#props' => ['size' => 'plain', 'label' => $label, 'value' => $value, 'source' => $source]
        + ($detail === '' ? [] : ['detail' => $detail]),
    ];
  }

}
