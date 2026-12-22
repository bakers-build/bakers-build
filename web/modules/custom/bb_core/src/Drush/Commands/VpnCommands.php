<?php

declare(strict_types=1);

namespace Drupal\bb_core\Drush\Commands;

use Drupal\Core\Site\Settings;
use Drupal\bb_core\Install\VpnConsumer;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * The private network's sign-in client.
 */
final class VpnCommands extends DrushCommands {

  /**
   * Writes the Headscale OIDC client.
   *
   * From VPN_DOMAIN and VPN_OIDC_CLIENT_SECRET (settings `bb_vpn`).
   */
  #[CLI\Command(name: 'bb:vpn-client')]
  #[CLI\Usage(name: 'drush bb:vpn-client', description: 'Creates or updates the headscale client; deploys run it.')]
  public function client(): void {
    $vpn = Settings::get('bb_vpn', []);
    if (empty($vpn['domain']) || empty($vpn['oidc_client_secret'])) {
      throw new \RuntimeException('Set VPN_DOMAIN and VPN_OIDC_CLIENT_SECRET to write the private network client.');
    }
    VpnConsumer::ensure($vpn['domain'], $vpn['oidc_client_secret']);
    $this->logger()?->success(dt('The private network client is set for @domain.', ['@domain' => $vpn['domain']]));
  }

}
