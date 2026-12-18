<?php

declare(strict_types=1);

namespace Drupal\bb_preview;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * The preview hosts: the proxy frps serves on each, and the link that made it.
 *
 * The route counts towards the conductor's limit and ends with the proxy; the
 * entry is how the gate sends visitors back in and outlives the proxy.
 */
final class PreviewHosts {

  public function __construct(
    private readonly KeyValueFactoryInterface $keyValue,
    private readonly PreviewSettings $settings,
  ) {}

  /**
   * Holds a host for a proxy; FALSE over the conductor's limit.
   *
   * A host the conductor already holds is taken over by the new proxy and
   * counts once.
   */
  public function open(string $host, string $conductorUuid, string $run, string $proxy): bool {
    $held = $this->routesOf($conductorUuid);
    if (!isset($held[$host]) && count($held) >= $this->settings->routeLimit()) {
      return FALSE;
    }
    $this->write($host, ['route' => ['conductor' => $conductorUuid, 'run' => $run, 'proxy' => $proxy]]);
    return TRUE;
  }

  /**
   * The conductor that shares the host, if any.
   */
  public function conductorOf(string $host): ?string {
    return $this->store()->get($host)['route']['conductor'] ?? NULL;
  }

  /**
   * Frees the host of a closed proxy; frps names only the proxy, not its host.
   */
  public function close(string $conductorUuid, string $run, string $proxy): void {
    foreach ($this->routesOf($conductorUuid) as $host => $route) {
      if ($route['run'] === $run && $route['proxy'] === $proxy) {
        $this->write($host, ['route' => NULL]);
      }
    }
  }

  /**
   * Frees every host of a conductor; a new login means the old session is gone.
   */
  public function reset(string $conductorUuid): void {
    foreach (array_keys($this->routesOf($conductorUuid)) as $host) {
      $this->write($host, ['route' => NULL]);
    }
  }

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
  public function setEntry(string $host, string $ticketUuid, string $key, array $query): void {
    $this->write($host, ['entry' => ['ticket' => $ticketUuid, 'key' => $key, 'query' => $query]]);
  }

  /**
   * The link of a host, if one answered with it.
   *
   * @return array{ticket: string, key: string, query: array<string, mixed>}|null
   *   The entry.
   */
  public function entry(string $host): ?array {
    return $this->store()->get($host)['entry'] ?? NULL;
  }

  /**
   * Replaces parts of a host's record; a record with nothing left goes.
   *
   * @param string $host
   *   The preview host.
   * @param array<string, array<string, mixed>|null> $parts
   *   The parts to set, NULL to drop one.
   */
  private function write(string $host, array $parts): void {
    $record = array_filter($parts + (array) $this->store()->get($host, []));
    if ($record === []) {
      $this->store()->delete($host);
      return;
    }
    $this->store()->set($host, $record);
  }

  /**
   * The conductor's routes, keyed by host.
   *
   * @return array<string, array{conductor: string, run: string, proxy: string}>
   *   The routes.
   */
  private function routesOf(string $conductorUuid): array {
    // shortcut: reads every host, fine for hundreds; index by conductor
    // when it grows.
    /** @var array<string, array{conductor: string, run: string, proxy: string}> $routes */
    $routes = array_filter(array_map(static fn (array $record): ?array => $record['route'] ?? NULL, $this->store()->getAll()));
    return array_filter($routes, static fn (array $route): bool => $route['conductor'] === $conductorUuid);
  }

  /**
   * The store.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValue->get('bb_preview.hosts');
  }

}
