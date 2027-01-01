<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbConductorInterface;

/**
 * Loads the conductor a tool input names.
 */
trait ConductorInputTrait {

  /**
   * The viewable conductor with the UUID, or an input error naming it.
   *
   * @throws \InvalidArgumentException
   */
  protected function readableConductor(string $uuid): BbConductorInterface {
    $storage = $this->entities()->getStorage('bb_conductor');
    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('uuid', $uuid)->range(0, 1)->execute();
    $conductor = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$conductor instanceof BbConductorInterface || !$conductor->access('view', $this->currentUser)) {
      throw new \InvalidArgumentException(sprintf('Conductor %s does not exist or is not readable.', $uuid));
    }
    return $conductor;
  }

}
