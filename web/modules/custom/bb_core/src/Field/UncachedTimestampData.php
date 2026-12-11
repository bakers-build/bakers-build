<?php

declare(strict_types=1);

namespace Drupal\bb_core\Field;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\UncacheableDependencyTrait;
use Drupal\Core\TypedData\Plugin\DataType\Timestamp;

/**
 * Timestamp typed data that the serializer bubbles as max-age 0.
 */
final class UncachedTimestampData extends Timestamp implements CacheableDependencyInterface {

  use UncacheableDependencyTrait;

}
