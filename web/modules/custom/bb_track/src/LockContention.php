<?php

declare(strict_types=1);

namespace Drupal\bb_track;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Time data is locked by another request; the user may retry.
 *
 * A 503 with Retry-After, so every entry path answers it as retryable.
 */
final class LockContention extends ServiceUnavailableHttpException {

  public function __construct() {
    parent::__construct(WorkTimeMutation::WAIT_SECONDS, 'Time data is being changed. Refresh and retry.');
  }

}
