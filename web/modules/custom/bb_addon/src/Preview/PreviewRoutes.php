<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Preview;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * The preview hosts frps currently serves, per conductor, for the route limit.
 */
final class PreviewRoutes {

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
  public function add(string $host, string $conductorUuid, string $ticketUuid, string $key, string $run, string $proxy): bool {
    $held = $this->ofConductor($conductorUuid);
    if (!isset($held[$host]) && count($held) >= $this->settings->routeLimit()) {
      return FALSE;
    }
    $this->store()->set($host, [
      'conductor' => $conductorUuid,
      'ticket' => $ticketUuid,
      'key' => $key,
      'run' => $run,
      'proxy' => $proxy,
    ]);
    return TRUE;
  }

  /**
   * The conductor that shares the host, if any.
   */
  public function conductorOf(string $host): ?string {
    $route = $this->store()->get($host);
    return is_array($route) ? $route['conductor'] : NULL;
  }

  /**
   * Frees the host of a closed proxy; frps names only the proxy, not its host.
   */
  public function close(string $conductorUuid, string $run, string $proxy): void {
    foreach ($this->ofConductor($conductorUuid) as $host => $route) {
      if ($route['run'] === $run && $route['proxy'] === $proxy) {
        $this->store()->delete($host);
      }
    }
  }

  /**
   * Frees every host of a conductor; a new login means the old session is gone.
   */
  public function reset(string $conductorUuid): void {
    $this->store()->deleteMultiple(array_keys($this->ofConductor($conductorUuid)));
  }

  /**
   * The conductor's routes, keyed by host.
   *
   * @return array<string, array{conductor: string, ticket: string, key: string, run: string, proxy: string}>
   *   The routes.
   */
  private function ofConductor(string $conductorUuid): array {
    // shortcut: reads every route, fine for hundreds; index by conductor
    // when it grows.
    return array_filter($this->store()->getAll(), static fn (array $route): bool => $route['conductor'] === $conductorUuid);
  }

  /**
   * The store.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValue->get('bb_preview.routes');
  }

}
