<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Display Builder display builds no display components.
 *
 * Drupal runs the formatter of every `content` component even when Display
 * Builder renders the entity, and throws the output away. The layout's sources
 * build their own formatters (`field_formatter:*`, `bb_field`) or read the
 * entity, so every component is wasted work on every row and belongs in
 * `hidden`.
 */
#[Group('bb_core')]
final class DisplayBuilderComponentsTest extends UnitTestCase {

  /**
   * The config homes that hold entity view displays.
   */
  private const HOMES = ['config/sync', 'recipes/bakers/config'];

  /**
   * Every Display Builder view display, per home.
   *
   * @return array<string, array{string}>
   *   The display file path per case.
   */
  public static function displays(): array {
    $cases = [];
    foreach (self::HOMES as $home) {
      foreach (glob(dirname(__DIR__, 7) . "/$home/core.entity_view_display.*.yml") ?: [] as $path) {
        if (str_contains((string) file_get_contents($path), "\n  display_builder:\n")) {
          $cases["$home: " . basename($path, '.yml')] = [$path];
        }
      }
    }
    return $cases;
  }

  /**
   * The display's `content` is empty.
   */
  #[DataProvider('displays')]
  public function testTheDisplayBuildsNoComponents(string $path): void {
    $display = Yaml::decode((string) file_get_contents($path));
    self::assertSame([], array_keys($display['content'] ?? []), basename($path) . ' builds components Display Builder throws away; move them to hidden.');
  }

}
