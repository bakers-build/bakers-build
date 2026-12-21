<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\bb_addon\LinkAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * What a link page reads from the runner's answer.
 */
#[Group('bb_addon')]
final class LinkAnswerTest extends UnitTestCase {

  /**
   * Only the first Markdown link counts, and only with an http(s) target.
   */
  #[DataProvider('markdownProvider')]
  public function testUrl(string $markdown, ?string $expected): void {
    self::assertSame($expected, LinkAnswer::fromResult(['markdown' => $markdown])->url);
  }

  /**
   * Answers and the URL each one opens.
   *
   * @return array<string, array{string, string|null}>
   *   Markdown and URL.
   */
  public static function markdownProvider(): array {
    return [
      'plain target' => [
        '[Log in](https://p.example.test/reset/1?destination=/node)',
        'https://p.example.test/reset/1?destination=/node',
      ],
      'upper-case scheme' => ['[Log in](HTTP://p.example.test/)', 'HTTP://p.example.test/'],
      'parenthesis and escaped label' => [
        '[Log \\[in\\] now](<https://p.example.test/a(b)?x=1>)',
        'https://p.example.test/a(b)?x=1',
      ],
      'script target' => ['[Log in](javascript:alert(1))', NULL],
      'relative target' => ['[Log in](/user/reset/1)', NULL],
      'no link' => ['Logged in, somewhere.', NULL],
      'empty' => ['', NULL],
    ];
  }

  /**
   * Without a result, or without Markdown in it, there is nothing to open.
   */
  public function testMissingResult(): void {
    foreach ([NULL, [], ['markdown' => ['x']]] as $result) {
      $answer = LinkAnswer::fromResult($result);
      self::assertNull($answer->url);
      self::assertFalse($answer->localOnly);
    }
  }

  /**
   * Access credentials stay beside the URL, never in its userinfo.
   */
  public function testCredentialsStayBesideTheUrl(): void {
    $answer = LinkAnswer::fromResult([
      'markdown' => '[Log in](<https://p.example.test/reset/1?x=1#top>)',
      'access' => ['user' => 'preview', 'password' => 'p@ss:w/rd'],
    ]);
    self::assertSame('https://p.example.test/reset/1?x=1#top', $answer->url);
    self::assertSame(['user' => 'preview', 'password' => 'p@ss:w/rd'], $answer->access);
    self::assertNull(LinkAnswer::fromResult(['markdown' => '[x](https://p.example.test)', 'access' => ['user' => 'u']])->access);
  }

  /**
   * The runner's closing line marks a link that works on its machine only.
   */
  public function testLocalOnly(): void {
    $link = '[Log in](<https://p.ddev.site/>)';
    self::assertTrue(LinkAnswer::fromResult(['markdown' => "$link\n\n" . LinkAnswer::LOCAL_ONLY . "\n"])->localOnly);
    self::assertFalse(LinkAnswer::fromResult(['markdown' => $link])->localOnly);
    self::assertFalse(LinkAnswer::fromResult(['markdown' => LinkAnswer::LOCAL_ONLY . "\n\n$link"])->localOnly);
  }

  /**
   * The runner still writes the line this class looks for.
   */
  public function testLocalOnlyLineIsTheRunners(): void {
    $source = file_get_contents(dirname(__DIR__, 7) . '/bakers-cli/conductor/src/plugins/links.ts');
    self::assertIsString($source);
    self::assertStringContainsString(LinkAnswer::LOCAL_ONLY, $source);
  }

}
