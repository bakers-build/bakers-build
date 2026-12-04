<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The committed app icons rendered from the theme logo.
 */
#[Group('bb_core')]
final class IconFilesTest extends UnitTestCase {

  /**
   * The web root, which holds favicon.ico and the theme.
   */
  private static function webRoot(): string {
    return dirname(__DIR__, 6);
  }

  /**
   * The ICO holds a 32 and a 48 px entry, both PNG-encoded.
   */
  public function testFaviconHoldsBothSizes(): void {
    self::assertFileExists(self::webRoot() . '/favicon.ico');
    $ico = (string) file_get_contents(self::webRoot() . '/favicon.ico');
    $header = unpack('vreserved/vtype/vcount', $ico);
    self::assertIsArray($header);
    self::assertSame(0, $header['reserved']);
    self::assertSame(1, $header['type']);
    $widths = [];
    for ($i = 0; $i < $header['count']; $i++) {
      $entry = unpack('Cwidth/Cheight/Ccolors/Creserved/vplanes/vbpp/Vsize/Voffset', $ico, 6 + 16 * $i);
      self::assertIsArray($entry);
      $widths[] = $entry['width'];
      self::assertSame("\x89PNG", substr($ico, $entry['offset'], 4));
    }
    self::assertSame([32, 48], $widths);
  }

  /**
   * The head icons are square PNGs of 192 and 180 px.
   */
  public function testPngSizes(): void {
    $theme = self::webRoot() . '/themes/custom/bb_theme/';
    foreach (['icon-192.png' => 192, 'apple-touch-icon.png' => 180] as $file => $size) {
      self::assertFileExists($theme . $file);
      $info = getimagesize($theme . $file);
      self::assertIsArray($info);
      self::assertSame([$size, $size, 'image/png'], [$info[0], $info[1], $info['mime']], $file);
    }
  }

}
