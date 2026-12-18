<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Preview;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;

/**
 * Which ticket link opened a preview host, so the gate can send people back.
 */
final class PreviewEntries {

  public function __construct(
    private readonly KeyValueFactoryInterface $keyValue,
  ) {}

  /**
   * Records the link that answered with this host.
   *
   * @param string $host
   *   The preview host.
   * @param string $ticketUuid
   *   The ticket.
   * @param string $key
   *   The link key.
   * @param array<string, mixed> $query
   *   The link's arguments.
   */
  public function set(string $host, string $ticketUuid, string $key, array $query): void {
    $this->keyValue->get('bb_preview.entries')->set($host, ['ticket' => $ticketUuid, 'key' => $key, 'query' => $query]);
  }

  /**
   * The link of a host, if one answered with it.
   *
   * @return array{ticket: string, key: string, query: array<string, mixed>}|null
   *   The entry.
   */
  public function get(string $host): ?array {
    return $this->keyValue->get('bb_preview.entries')->get($host);
  }

}
