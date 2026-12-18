<?php

declare(strict_types=1);

namespace Drupal\bb_preview;

use Drupal\Core\Site\Settings;

/**
 * The shared preview server's settings (`$settings['bakers_preview']`).
 */
final class PreviewSettings {

  /**
   * The preview zone, e.g. `bakers-preview.dev`; NULL turns previews off.
   */
  public function domain(): ?string {
    $domain = $this->value('domain');
    return is_string($domain) && $domain !== '' ? strtolower($domain) : NULL;
  }

  /**
   * The shared secret in the frps plugin path; NULL refuses every call.
   */
  public function secret(): ?string {
    $secret = $this->value('secret');
    return is_string($secret) && $secret !== '' ? $secret : NULL;
  }

  /**
   * The app's base URL, where the gate sends a visitor without a cookie.
   */
  public function appUrl(): string {
    return rtrim((string) $this->value('app_url'), '/');
  }

  /**
   * How many preview hosts one conductor may hold at once.
   */
  public function routeLimit(): int {
    return (int) ($this->value('route_limit') ?? 20);
  }

  /**
   * The bandwidth limit frps enforces per proxy, in frp's notation.
   */
  public function bandwidth(): string {
    return (string) ($this->value('bandwidth') ?? '2MB');
  }

  /**
   * Where runners reach frps; default `frp.<domain>`.
   */
  public function frpAddr(): ?string {
    $addr = $this->value('frp_addr');
    if (is_string($addr) && $addr !== '') {
      return $addr;
    }
    $domain = $this->domain();
    return $domain === NULL ? NULL : "frp.$domain";
  }

  /**
   * The port of that address; default 443.
   */
  public function frpPort(): int {
    return (int) ($this->value('frp_port') ?? 443);
  }

  /**
   * The frpc transport protocol: `wss` behind TLS, `websocket` without.
   */
  public function frpProtocol(): string {
    return (string) ($this->value('frp_protocol') ?? 'wss');
  }

  /**
   * Whether the host, without port, is one label under the preview zone.
   */
  public function isPreviewHost(string $host): bool {
    $domain = $this->domain();
    return $domain !== NULL && preg_match('/^[a-z0-9-]+\.' . preg_quote($domain, '/') . '$/', strtolower($host)) === 1;
  }

  /**
   * One setting.
   */
  private function value(string $key): mixed {
    $settings = Settings::get('bakers_preview', []);
    return is_array($settings) ? ($settings[$key] ?? NULL) : NULL;
  }

}
