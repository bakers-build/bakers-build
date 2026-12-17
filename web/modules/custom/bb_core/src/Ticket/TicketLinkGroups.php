<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\bb_core\Link\LinkKind;

/**
 * Sorts a ticket's links into the header strip and the Testing tab.
 *
 * Reads the `options.bakers.kind` that `LinkNormalizer` stores on save. Rows
 * keep the field's order, the order a human curated. Pure: no loads, no
 * services.
 */
final class TicketLinkGroups {

  /**
   * The header strip's groups and the kinds each holds.
   */
  private const STRIP = [
    'Code' => [LinkKind::MR, LinkKind::BRANCH, LinkKind::CI],
    'Context' => [LinkKind::DESIGN, LinkKind::DOC, LinkKind::CHAT],
  ];

  /**
   * The kinds shown on the Testing tab only.
   */
  private const TEST = [LinkKind::REPORT, LinkKind::DDEV, LinkKind::ENTRY];

  /**
   * The extra props a `report` row renders when — and only when — it has them.
   */
  private const REPORT_PROPS = ['passed', 'failed', 'duration'];

  /**
   * The header strip: Code, then Context with the origin last.
   *
   * @param array<int, array<string, mixed>> $values
   *   The raw `links` field value: a list of `{uri, title, options?}` items.
   * @param string $origin
   *   The ticket's origin URL, or '' for none.
   *
   * @return list<array{label: string, links: list<array<string, mixed>>}>
   *   The groups that have links, in order.
   */
  public static function strip(array $values, string $origin): array {
    $rows = self::rows($values);
    $groups = [];
    foreach (self::STRIP as $label => $kinds) {
      $links = array_values(array_filter($rows, static fn(array $row): bool => in_array($row['kind'], $kinds, TRUE)));
      if ($label === 'Context' && self::isWeb($origin)) {
        $links[] = ['url' => $origin, 'title' => 'Origin', 'kind' => LinkKind::DOC];
      }
      if ($links !== []) {
        $groups[] = ['label' => $label, 'links' => $links];
      }
    }
    return $groups;
  }

  /**
   * The test links: the `report`, `ddev` and `entry` rows, as `link-group` rows.
   *
   * @param array<int, array<string, mixed>> $values
   *   The raw `links` field value.
   *
   * @return list<array<string, mixed>>
   *   The rows, in field order.
   */
  public static function testLinks(array $values): array {
    return array_values(array_filter(
      self::rows($values),
      static fn(array $row): bool => in_array($row['kind'], self::TEST, TRUE),
    ));
  }

  /**
   * The rows of the items whose URL is a web address.
   *
   * The field is also written outside the form's validation (JSON:API, older
   * values), so a script or data URL must never reach an `href`.
   *
   * @param array<int, array<string, mixed>> $values
   *   The raw `links` field value.
   *
   * @return list<array<string, mixed>>
   *   The rows, in field order.
   */
  private static function rows(array $values): array {
    return array_values(array_filter(
      array_map(self::row(...), $values),
      static fn(array $row): bool => self::isWeb($row['url']),
    ));
  }

  /**
   * Whether a URL is an http(s) address.
   */
  private static function isWeb(string $url): bool {
    return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], TRUE);
  }

  /**
   * Maps one raw link item to one row.
   *
   * @param array<string, mixed> $value
   *   A raw `{uri, title, options?}` field item.
   *
   * @return array<string, mixed>
   *   The row, always carrying `url`, a non-empty `title` and `kind`.
   */
  private static function row(array $value): array {
    $uri = (string) ($value['uri'] ?? '');
    $bakers = (array) ($value['options']['bakers'] ?? []);
    $kind = self::kind($uri, $bakers);

    $row = [
      'url' => $uri,
      'title' => (string) ($value['title'] ?? '') ?: ((string) parse_url($uri, PHP_URL_HOST) ?: $uri),
      'kind' => $kind,
    ];
    // Counts belong to the report row only; no other row renders them.
    if ($kind === LinkKind::REPORT) {
      foreach (self::REPORT_PROPS as $prop) {
        if (isset($bakers[$prop])) {
          $row[$prop] = $bakers[$prop];
        }
      }
    }
    return $row;
  }

  /**
   * The row's kind: the stored one when it is specific, else from the URI.
   *
   * A stored `doc` is derived again, so links saved before `LinkKind` knew a
   * shape (GitHub) still sort; an unknown value from an import would otherwise
   * put the link in no group.
   *
   * @param string $uri
   *   The link URI.
   * @param array<string, mixed> $bakers
   *   The item's `options.bakers` map.
   */
  private static function kind(string $uri, array $bakers): string {
    $stored = (string) ($bakers['kind'] ?? '');
    return $stored !== LinkKind::DOC && in_array($stored, LinkKind::KINDS, TRUE) ? $stored : LinkKind::fromUri($uri);
  }

}
