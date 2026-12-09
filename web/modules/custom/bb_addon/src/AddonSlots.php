<?php

declare(strict_types=1);

namespace Drupal\bb_addon;

/**
 * The named extension points an addon can declare, and who sits in each.
 */
final class AddonSlots {

  public const string OVERVIEW_SIDEBAR = 'TICKET_OVERVIEW_SIDEBAR';

  public const string TESTING_SIDEBAR = 'TICKET_TESTING_SIDEBAR';

  public const array ALL = [self::OVERVIEW_SIDEBAR, self::TESTING_SIDEBAR];

  /**
   * The slots a definition declares, slot to weight; first duplicate wins.
   *
   * Unknown names are kept: the UIs decide what they render.
   *
   * @param array<string, mixed> $definition
   *   The addon definition.
   *
   * @return array<string, int>
   *   Weight by slot name.
   */
  public static function declared(array $definition): array {
    $slots = [];
    foreach ($definition['slots'] ?? [] as $declaration) {
      $slots += [(string) $declaration['slot'] => (int) ($declaration['weight'] ?? 0)];
    }
    return $slots;
  }

  /**
   * The addons declaring a slot, by weight, then label case-insensitively.
   *
   * @param array<array-key, \Drupal\bb_addon\Entity\BbAddonInterface> $addons
   *   The addons.
   * @param string $slot
   *   The slot name.
   *
   * @return array<string, \Drupal\bb_addon\Entity\BbAddonInterface>
   *   The members keyed by addon name.
   */
  public static function inSlot(array $addons, string $slot): array {
    $members = [];
    foreach ($addons as $addon) {
      $weight = self::declared($addon->definition())[$slot] ?? NULL;
      if ($weight !== NULL) {
        $members[] = [$weight, mb_strtolower($addon->label()), $addon];
      }
    }
    // strcmp, not <=>: numeric-looking labels sort as strings, as in JS.
    usort($members, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: strcmp($a[1], $b[1]));
    $sorted = [];
    foreach ($members as [, , $addon]) {
      $sorted[$addon->name()] = $addon;
    }
    return $sorted;
  }

}
