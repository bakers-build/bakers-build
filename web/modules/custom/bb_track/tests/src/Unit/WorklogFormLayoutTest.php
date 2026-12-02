<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Unit;

use Drupal\bb_track\Form\WorklogFormLayout;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Durations format as H:MM, with one leading sign when negative.
 */
#[Group('bb_track')]
final class WorklogFormLayoutTest extends UnitTestCase {

  /**
   * Each second count formats to the expected text.
   */
  #[DataProvider('durations')]
  public function testFormatDuration(int $seconds, string $expected): void {
    self::assertSame($expected, WorklogFormLayout::formatDuration($seconds));
  }

  /**
   * Seconds and their text.
   *
   * @return array<string, array{int, string}>
   *   Cases.
   */
  public static function durations(): array {
    return [
      'zero' => [0, '0:00'],
      'hour and a half' => [5400, '1:30'],
      'overspent hour and a half' => [-5400, '-1:30'],
      'overspent half hour' => [-1800, '-0:30'],
    ];
  }

}
