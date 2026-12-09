<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Unit;

use Drupal\bb_addon\AddonSlots;
use Drupal\bb_addon\Entity\BbAddonInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Slot declarations normalise; slot members sort by weight, then label.
 */
#[Group('bb_addon')]
final class AddonSlotsTest extends UnitTestCase {

  /**
   * Add-ons in a slot are ordered by weight, then label case-insensitively.
   */
  public function testInSlotSortsByWeightThenLabel(): void {
    $slot = AddonSlots::TESTING_SIDEBAR;
    $addons = [
      'b' => $this->addon('b', 'beta', [['slot' => $slot, 'weight' => 1]]),
      'a' => $this->addon('a', 'Alpha', [['slot' => $slot, 'weight' => 1]]),
      'z' => $this->addon('z', 'Zed', [['slot' => $slot, 'weight' => -3]]),
      'o' => $this->addon('o', 'Other', [['slot' => AddonSlots::OVERVIEW_SIDEBAR]]),
      'n' => $this->addon('n', '', []),
    ];
    self::assertSame(['z', 'a', 'b'], array_keys(AddonSlots::inSlot($addons, $slot)));
  }

  /**
   * Numeric-looking labels compare as strings, like the terminal UI.
   */
  public function testInSlotComparesLabelsAsStrings(): void {
    $slot = AddonSlots::TESTING_SIDEBAR;
    $addons = [
      'nine' => $this->addon('nine', '9', [['slot' => $slot]]),
      'ten' => $this->addon('ten', '10', [['slot' => $slot]]),
    ];
    self::assertSame(['ten', 'nine'], array_keys(AddonSlots::inSlot($addons, $slot)));
  }

  /**
   * Unknown names stay, a missing weight is 0 and the first duplicate wins.
   */
  public function testDeclaredNormalises(): void {
    self::assertSame(['NOPE' => 0, 'X' => 2], AddonSlots::declared([
      'slots' => [['slot' => 'NOPE'], ['slot' => 'X', 'weight' => 2], ['slot' => 'X', 'weight' => 7]],
    ]));
    self::assertSame([], AddonSlots::declared([]));
  }

  /**
   * A stub add-on.
   *
   * @param string $name
   *   The name.
   * @param string $label
   *   The label; empty falls back to the name.
   * @param array<int, array<string, mixed>> $slots
   *   The declared slots.
   */
  private function addon(string $name, string $label, array $slots): BbAddonInterface {
    $addon = $this->createStub(BbAddonInterface::class);
    $addon->method('name')->willReturn($name);
    $addon->method('label')->willReturn($label === '' ? $name : $label);
    $addon->method('definition')->willReturn(['slots' => $slots]);
    return $addon;
  }

}
