<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit\Ticket;

use Drupal\bb_core\Ticket\OriginUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the one check every origin writer shares.
 */
#[CoversClass(OriginUrl::class)]
final class OriginUrlTest extends TestCase {

  /**
   * An absolute http(s) URL is kept trimmed; blank means none.
   */
  #[DataProvider('accepted')]
  public function testCleanKeepsHttpUrls(string $given, string $expected): void {
    self::assertSame($expected, OriginUrl::clean($given));
  }

  /**
   * Accepted inputs and their stored form.
   */
  public static function accepted(): array {
    return [
      'trimmed' => ['  https://github.com/a/b/issues/1 ', 'https://github.com/a/b/issues/1'],
      'uppercase scheme' => ['HTTPS://x.example/1', 'HTTPS://x.example/1'],
      'http' => ['http://jira.example.com/browse/LE-7', 'http://jira.example.com/browse/LE-7'],
      'blank' => ['   ', ''],
      'at the limit' => [$limit = 'https://x.example/' . str_repeat('a', 2048 - 18), $limit],
    ];
  }

  /**
   * Anything else is refused with the tools' message.
   */
  #[DataProvider('refused')]
  public function testCleanRefusesOtherValues(string $given): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Origin must be a full http or https URL of at most 2048 characters.');
    OriginUrl::clean($given);
  }

  /**
   * Refused inputs.
   */
  public static function refused(): array {
    return [
      'ftp' => ['ftp://x/1'],
      'javascript' => ['javascript:alert(1)'],
      'bare reference' => ['#19'],
      'no scheme' => ['x.example/1'],
      'too long' => ['https://x.example/' . str_repeat('a', 2048 - 17)],
    ];
  }

}
