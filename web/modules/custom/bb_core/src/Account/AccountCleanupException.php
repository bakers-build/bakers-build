<?php

declare(strict_types=1);

namespace Drupal\bb_core\Account;

/**
 * A shut down or delete blocked the account, but did not fully complete.
 */
final class AccountCleanupException extends \RuntimeException {}
