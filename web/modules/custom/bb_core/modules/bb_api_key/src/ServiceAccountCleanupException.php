<?php

declare(strict_types=1);

namespace Drupal\bb_api_key;

/**
 * Disable or delete blocked the account, but did not fully complete.
 */
final class ServiceAccountCleanupException extends \RuntimeException {}
