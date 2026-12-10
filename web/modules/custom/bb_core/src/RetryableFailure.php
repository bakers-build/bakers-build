<?php

declare(strict_types=1);

namespace Drupal\bb_core;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Finds a retryable failure that an entity save or other wrapper hides.
 */
final class RetryableFailure {

  /**
   * The first 503 in the throwable's chain, if any.
   */
  public static function find(\Throwable $error): ?ServiceUnavailableHttpException {
    for (; $error !== NULL; $error = $error->getPrevious()) {
      if ($error instanceof ServiceUnavailableHttpException) {
        return $error;
      }
    }
    return NULL;
  }

}
