<?php

declare(strict_types=1);

namespace Drupal\bb_track;

/**
 * Time data is locked by another request; the user may retry.
 */
final class LockContention extends \RuntimeException {

  public function __construct() {
    parent::__construct('Time data is being changed. Refresh and retry.');
  }

}
