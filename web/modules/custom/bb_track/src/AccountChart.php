<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The course of an account as a `bb_theme:threshold-chart`.
 */
final class AccountChart {

  /**
   * Axis steps that read well, times a power of ten.
   */
  private const array STEPS = [1, 1.5, 2, 2.5, 3, 3.5, 4, 5, 6, 8, 10];

  /**
   * The chart of the recorded money or hours against the budget.
   *
   * @param array<string, mixed> $detail
   *   AccountFigures::detail() of an account with a course.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $limit_label
   *   What the limit is called.
   *
   * @return array<string, mixed>
   *   The component.
   */
  public static function build(array $detail, TranslatableMarkup $limit_label): array {
    $course = $detail['course'];
    $today = $detail['today'];
    $hours = $course['unit'] === 'hours';
    $scale = $hours ? 3600 : 100;
    $label = static fn (int $value): string => $hours ? AccountFormat::shortHours($value) : AccountFormat::money($value);
    $points = array_map(static fn (array $point): array => [
      'at' => $point['date'],
      'value' => $point['value'] / $scale,
      'label' => self::short($point['date'], $today),
      'value_label' => $label($point['value']),
    ], $course['points']);
    $values = array_column($course['points'], 'value');
    $exceeded = AccountFormat::exceeded($detail);
    // Without a limit in the drawn unit no part of the line can be critical.
    $over = $exceeded !== NULL && $course['limit'] !== NULL;
    $props = [
      'label' => (string) new TranslatableMarkup('Budget over time'),
      'over' => $over,
      'points' => $points,
      'ticks' => array_map(static fn (float $tick): array => [
        'value' => $tick,
        'label' => $label((int) round($tick * $scale)),
      ], self::ticks(max([0, (int) $course['limit'], ...$values]) / $scale)),
      'dates' => self::dates(array_column($course['points'], 'date'), $today),
    ];
    if ($points !== []) {
      $props['end_label'] = (string) new TranslatableMarkup('Recorded @amount', ['@amount' => $label(end($values))]);
    }
    if ($over) {
      $props['status'] = $exceeded;
    }
    if ($course['limit'] !== NULL) {
      $props['limit'] = ['value' => $course['limit'] / $scale, 'label' => $limit_label . ' ' . $label($course['limit'])];
    }
    return ['#type' => 'component', '#component' => 'bb_theme:threshold-chart', '#props' => $props];
  }

  /**
   * Four or five grid lines from 0 to just above the highest value.
   *
   * @return list<float>
   *   The values.
   */
  private static function ticks(float $highest): array {
    $highest = $highest > 0 ? $highest : 1.0;
    $best = NULL;
    foreach ([3, 4] as $count) {
      $power = 10 ** floor(log10($highest / $count));
      foreach (self::STEPS as $step) {
        $top = $step * $power * $count;
        if ($top >= $highest && ($best === NULL || $top < $best[0])) {
          $best = [$top, $step * $power, $count];
        }
      }
    }
    return array_map(static fn (int $line): float => (float) ($line * $best[1]), range(0, $best[2]));
  }

  /**
   * The first day, up to three month starts and the last day.
   *
   * @param list<string> $days
   *   The days of the points.
   * @param string $today
   *   The current day.
   *
   * @return list<array{at: string, label: string}>
   *   The date axis.
   */
  private static function dates(array $days, string $today): array {
    if ($days === []) {
      return [];
    }
    $first = new \DateTimeImmutable($days[0]);
    $last = new \DateTimeImmutable(end($days));
    // A label this close to either end would run into the end's own.
    $edge = intdiv((int) $first->diff($last)->days, 8);
    $starts = [];
    $month = $first->modify('first day of next month');
    while ($month < $last->modify("-$edge days")) {
      if ($month > $first->modify("+$edge days")) {
        $starts[] = $month;
      }
      $month = $month->modify('+1 month');
    }
    $every = max(1, (int) ceil(count($starts) / 3));
    $long = $first->diff($last)->days > 365;
    $dates = [['at' => $days[0], 'label' => self::short($days[0], $today)]];
    foreach ($starts as $index => $start) {
      if ($index % $every === 0) {
        $dates[] = ['at' => $start->format('Y-m-d'), 'label' => $start->format($long ? 'M Y' : 'M')];
      }
    }
    if ($days[0] !== end($days)) {
      $dates[] = [
        'at' => end($days),
        'label' => end($days) === $today ? (string) new TranslatableMarkup('Today') : self::short(end($days), $today),
      ];
    }
    return $dates;
  }

  /**
   * A day without its year while that is the current one.
   */
  private static function short(string $date, string $today): string {
    return AccountFormat::day($date, substr($date, 0, 4) === substr($today, 0, 4) ? 'j M' : 'j M Y');
  }

}
