<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Component\Datetime\Time;

/**
 * A clock that runs a settable number of seconds ahead.
 */
final class ShiftableTime extends Time {

  /**
   * Seconds added to every reading.
   */
  public static int $offset = 0;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return parent::getRequestTime() + self::$offset;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return parent::getCurrentTime() + self::$offset;
  }

}
