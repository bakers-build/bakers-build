<?php

declare(strict_types=1);

namespace Drupal\bb_core\Conductor;

use Drupal\bb_core\Entity\BbMachineInterface;

/**
 * What a registration says about the address of its machine.
 */
final class MachineAddressReport {

  /**
   * Stores the reported direct address and private network state.
   *
   * An older runner sends the private network's address as connection_url and
   * no vpn_joined: its own address means joined, NULL clears both. A reported
   * vpn_joined wins, and whatever is not reported stays.
   *
   * @param \Drupal\bb_core\Entity\BbMachineInterface $machine
   *   The machine to change; the caller saves it.
   * @param array<string, mixed> $attrs
   *   Registration attributes, connection_url already validated.
   */
  public static function apply(BbMachineInterface $machine, array $attrs): void {
    if (array_key_exists('connection_url', $attrs)) {
      $url = $attrs['connection_url'];
      $own = $url !== NULL && MachineConnectionUrl::isPrivateAddress($url, $machine->getHostKey());
      $machine->set('direct_url', $own ? NULL : $url);
      if ($own || $url === NULL) {
        $machine->set('vpn_joined', $own);
      }
    }
    if (is_bool($attrs['vpn_joined'] ?? NULL)) {
      $machine->set('vpn_joined', $attrs['vpn_joined']);
    }
  }

}
