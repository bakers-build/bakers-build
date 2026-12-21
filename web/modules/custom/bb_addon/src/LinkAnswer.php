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

  /**
   * Constructs the answer.
   *
   * @param string|null $url
   *   The link, NULL without one.
   * @param bool $localOnly
   *   Whether no tunnel shares it.
   * @param array{user: string, password: string}|null $access
   *   The tunnel's basic-auth credentials, NULL for an open link.
   */
  private function __construct(
    public ?string $url,
    public bool $localOnly,
    public ?array $access = NULL,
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
    // Shown beside the link, never in it: a `user:pass@host` page cannot
    // rewrite its own history, which every htmx click does.
    $access = is_array($access) && is_string($access['user'] ?? NULL) && is_string($access['password'] ?? NULL)
      ? ['user' => $access['user'], 'password' => $access['password']]
      : NULL;
    return new self($url, str_ends_with(trim($markdown), self::LOCAL_ONLY), $access);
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

}
