<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Unit\Statistics;

use Drupal\Tests\UnitTestCase;
use Drupal\bb_track\Statistics\BudgetsTable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a row of the Budgets tab says about its figures.
 */
#[CoversClass(BudgetsTable::class)]
#[Group('bb_track')]
final class BudgetsTableTest extends UnitTestCase {

  /**
   * Budget, recorded, bar and remaining of one row.
   *
   * @param array<string, mixed> $row
   *   Overrides of a row of Budgets::read().
   * @param array<string, string> $texts
   *   The expected lines by column, joined by " / ".
   * @param array<string, int>|null $bar
   *   The expected share of the bar, NULL for no bar.
   * @param bool $red
   *   Whether the remaining value is red.
   */
  #[DataProvider('amounts')]
  public function testAmounts(array $row, array $texts, ?array $bar, bool $red): void {
    $cells = BudgetsTable::amounts(self::row($row), '2026-12');
    self::assertSame($texts, array_map(self::text(...), array_diff_key($cells, ['use' => 0])));
    $share = array_intersect_key($cells['use'] ?? [], ['share' => 0, 'limit_share' => 0]);
    self::assertSame($bar ?? [], $share);
    self::assertSame($red, str_contains(json_encode($cells, JSON_THROW_ON_ERROR), 'critical'));
  }

  /**
   * Rows and what they show.
   *
   * @return array<string, array<int, mixed>>
   *   Row, texts, bar, red.
   */
  public static function amounts(): array {
    return [
      'within' => [
        ['shown' => self::figures(440000, 89640, 273500, 166500), 'status' => 'within'],
        ['budget' => '€4,400 / total', 'recorded' => '€2,735 / 24.9 h', 'remaining' => '€1,665 / 38% left'],
        ['share' => 62],
        FALSE,
      ],
      'over' => [
        ['shown' => self::figures(1092000, 442800, 1355200, -263200), 'status' => 'over'],
        ['budget' => '€10,920 / total', 'recorded' => '€13,552 / 123 h', 'remaining' => '−€2,632 / 24% over'],
        ['limit_share' => 81],
        TRUE,
      ],
      'a trace over still shows red' => [
        ['shown' => self::figures(10000000, 3600, 10000040, -40), 'status' => 'over'],
        ['budget' => '€100,000 / total', 'recorded' => '€100,000 / 1.0 h', 'remaining' => '−€0.40 / <1% over'],
        ['limit_share' => 99],
        TRUE,
      ],
      'exactly used up is not over' => [
        ['shown' => self::figures(10000, 3600, 10000, 0), 'status' => 'within'],
        ['budget' => '€100 / total', 'recorded' => '€100 / 1.0 h', 'remaining' => '€0 / 0% left'],
        ['share' => 100],
        FALSE,
      ],
      'zero budget, used' => [
        ['shown' => self::figures(0, 3600, 10000, -10000), 'status' => 'over'],
        ['budget' => '€0 / total', 'recorded' => '€100 / 1.0 h', 'remaining' => '−€100 / over'],
        ['limit_share' => 0],
        TRUE,
      ],
      'zero budget, unused' => [
        ['shown' => self::figures(0, 0, 0, 0), 'status' => 'within'],
        ['budget' => '€0 / total', 'recorded' => '€0 / 0 h', 'remaining' => '€0'],
        ['share' => 0],
        FALSE,
      ],
      'milestones are counted' => [
        [
          'figures' => ['parts' => [['key' => 'milestone:a'], ['key' => 'milestone:b']]],
          'shown' => self::figures(440000, 89640, 273500, 166500),
          'status' => 'within',
        ],
        ['budget' => '€4,400 / 2 milestones', 'recorded' => '€2,735 / 24.9 h', 'remaining' => '€1,665 / 38% left'],
        ['share' => 62],
        FALSE,
      ],
      'hours of a month' => [
        [
          'figures' => ['unit' => 'hours'],
          'shown' => self::figures(36000, 27000, NULL, 9000),
          'month' => '2026-12',
          'status' => 'within',
        ],
        ['budget' => '10.0 h / per month', 'recorded' => '7.5 h / December', 'remaining' => '2.5 h / 25% left'],
        ['share' => 75],
        FALSE,
      ],
      'hours over' => [
        ['figures' => ['unit' => 'hours'], 'shown' => self::figures(3600, 7200, 20000, -3600), 'status' => 'over'],
        ['budget' => '1.0 h / total', 'recorded' => '2.0 h / €200', 'remaining' => '−1.0 h / 100% over'],
        ['limit_share' => 50],
        TRUE,
      ],
      'a month of last year has its year' => [
        ['shown' => self::figures(10000, 3600, 1000, 9000), 'month' => '2025-11', 'status' => 'within'],
        ['budget' => '€100 / per month', 'recorded' => '€10 / November 2025', 'remaining' => '€90 / 90% left'],
        ['share' => 10],
        FALSE,
      ],
      'no rate' => [
        ['shown' => self::figures(10000, 3600, NULL, NULL), 'status' => NULL],
        ['budget' => '€100 / total', 'recorded' => 'Unknown / 1.0 h', 'remaining' => 'Unknown'],
        NULL,
        FALSE,
      ],
      'no budget' => [
        [
          'figures' => ['unit' => NULL, 'month_seconds' => 46080],
          'shown' => self::figures(NULL, 99999, 5000, NULL),
          'status' => 'none',
        ],
        ['budget' => 'No budget', 'recorded' => '12.8 h / December', 'remaining' => '—'],
        NULL,
        FALSE,
      ],
    ];
  }

  /**
   * Ready to bill, with the way to a sheet or the reason there is none.
   */
  public function testReady(): void {
    $create = ['kind' => 'link', 'value' => 'Create sheet'];
    self::assertSame('€908 / Create sheet', self::text(BudgetsTable::ready(90800, NULL, $create)));
    self::assertSame('Unknown / Create sheet', self::text(BudgetsTable::ready(NULL, NULL, $create)));
    self::assertSame('— / Not released', self::text(BudgetsTable::ready(0, 'unreleased', NULL)));
    self::assertSame('€10 / On a draft', self::text(BudgetsTable::ready(1000, 'draft', NULL)));
    self::assertSame('—', self::text(BudgetsTable::ready(0, NULL, NULL)));
  }

  /**
   * Whole euros on screen, the cents they hide on hover and focus.
   */
  public function testMoneyKeepsItsCents(): void {
    self::assertSame(['kind' => 'text', 'value' => '€1,235', 'exact' => '€1,234.56'], BudgetsTable::money(123456));
    self::assertSame(['kind' => 'text', 'value' => '−€1,235', 'exact' => '−€1,234.56'], BudgetsTable::money(-123456));
    self::assertSame(['kind' => 'text', 'value' => '€12'], BudgetsTable::money(1200));
  }

  /**
   * A row with these overrides.
   *
   * @param array<string, mixed> $row
   *   The overrides.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private static function row(array $row): array {
    return array_replace_recursive([
      'figures' => ['unit' => 'amount', 'month_seconds' => 0, 'parts' => []],
      'month' => NULL,
    ], $row);
  }

  /**
   * Figures as AccountFigures returns them.
   *
   * @return array<string, int|null>
   *   The figures.
   */
  private static function figures(?int $budget, int $seconds, ?int $amount, ?int $remaining): array {
    return [
      'budget' => $budget,
      'recorded_seconds' => $seconds,
      'recorded_amount' => $amount,
      'remaining' => $remaining,
    ];
  }

  /**
   * The lines of a cell, joined by " / ".
   *
   * @param array<string, mixed> $cell
   *   The cell.
   */
  private static function text(array $cell): string {
    return $cell['kind'] === 'stack' ? implode(' / ', array_map(static fn (array $line): string => $line[0]['value'], $cell['lines'])) : $cell['value'];
  }

}
