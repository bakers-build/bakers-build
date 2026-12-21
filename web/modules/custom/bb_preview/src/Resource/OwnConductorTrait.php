<?php

declare(strict_types=1);

namespace Drupal\bb_preview\Resource;

use Drupal\bb_core\Entity\BbConductorInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The active conductor the current user runs, by its registration id.
 *
 * Needs `$entityTypeManager`, `$currentUser` and `$registrar` properties.
 */
trait OwnConductorTrait {

  /**
   * Loads the conductor, or refuses with 403.
   */
  protected function ownConductor(mixed $conductorId): BbConductorInterface {
    $conductors = is_string($conductorId) && $conductorId !== ''
      ? $this->entityTypeManager->getStorage('bb_conductor')->loadByProperties(['conductor_id' => $conductorId])
      : [];
    $conductor = reset($conductors);
    if (!$conductor instanceof BbConductorInterface
      || !$conductor->get('active')->value
      || !$this->registrar->serves($conductor, $this->currentUser)) {
      throw new AccessDeniedHttpException('Only the owner of an active runner gets its preview and VPN settings.');
    }
    return $conductor;
  }

}
