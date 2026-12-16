<?php

declare(strict_types=1);

namespace Drupal\bb_addon;

/**
 * What the runner answered to a `links.<key>` message.
 */
final readonly class LinkAnswer {

  /**
   * The runner's closing line for a link no tunnel shares.
   *
   * Written by `bakers-cli/conductor/src/plugins/links.ts`.
   */
  public const LOCAL_ONLY = '_local only — no tunnel runs_';

  private function __construct(
    public ?string $url,
    public bool $localOnly,
  ) {}

  /**
   * Reads a message result.
   *
   * @param array<string, mixed>|null $result
   *   The result, NULL when none was written.
   */
  public static function fromResult(?array $result): self {
    $markdown = is_string($result['markdown'] ?? NULL) ? $result['markdown'] : '';
    $url = self::firstWebLink($markdown);
    $access = $result['access'] ?? NULL;
    if ($url !== NULL && is_array($access) && is_string($access['user'] ?? NULL) && is_string($access['password'] ?? NULL)) {
      $url = self::withUserinfo($url, $access['user'], $access['password']);
    }
    return new self($url, str_ends_with(trim($markdown), self::LOCAL_ONLY));
  }

  /**
   * The first Markdown link target of the answer, if it is http(s).
   */
  private static function firstWebLink(string $markdown): ?string {
    if (!preg_match('/\[(?:[^\]\\\\]|\\\\.)*\]\((?:<([^>\s]+)>|([^)\s]+))\)/', $markdown, $match)) {
      return NULL;
    }
    $target = $match[1] !== '' ? $match[1] : $match[2];
    $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], TRUE) ? $target : NULL;
  }

  /**
   * The URL with basic-auth userinfo, the only place the credentials meet it.
   */
  private static function withUserinfo(string $url, string $user, string $password): string {
    return substr_replace($url, rawurlencode($user) . ':' . rawurlencode($password) . '@', strpos($url, '://') + 3, 0);
  }

}
