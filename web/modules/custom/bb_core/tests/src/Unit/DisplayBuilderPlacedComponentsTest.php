<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Display Builder display builds only the fields its layout places.
 *
 * Drupal runs the formatter of every `content` component even when Display
 * Builder renders the entity, and throws the output away. A component no
 * builder source names is wasted work on every row, so it belongs in `hidden`.
 */
#[Group('bb_core')]
final class DisplayBuilderPlacedComponentsTest extends UnitTestCase {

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
   * Every `content` component is named by a source of the layout.
   */
  #[DataProvider('displays')]
  public function testEveryBuiltComponentIsPlaced(string $path): void {
    $display = Yaml::decode((string) file_get_contents($path));
    $named = $this->namedFields($display['third_party_settings']['display_builder']['sources'] ?? []);
    $unplaced = array_values(array_diff(array_keys($display['content'] ?? []), $named));
    self::assertSame([], $unplaced, basename($path) . ' builds components its layout never places; move them to hidden.');
  }

  /**
   * Field names the sources of a layout render.
   *
   * A field formatter source names it in its plugin ID, `bb_field` in its
   * `field` setting and an overview cell in its `part`.
   *
   * @param array<mixed> $tree
   *   A layout subtree.
   *
   * @return list<string>
   *   The named fields.
   */
  private function namedFields(array $tree): array {
    $names = [];
    if (is_string($tree['source_id'] ?? NULL)) {
      $source = (array) ($tree['source'] ?? []);
      if (str_starts_with($tree['source_id'], 'field_formatter:')) {
        $names[] = substr(strrchr($tree['source_id'], ':') ?: '', 1);
      }
      foreach (['field', 'part'] as $key) {
        if (is_string($source[$key] ?? NULL)) {
          $names[] = $source[$key];
        }
      }
    }
    foreach ($tree as $child) {
      if (is_array($child)) {
        $names = [...$names, ...$this->namedFields($child)];
      }
    }
    return $names;
  }

}
