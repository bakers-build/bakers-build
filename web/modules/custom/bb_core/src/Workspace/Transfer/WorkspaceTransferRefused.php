<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer;

/**
 * A workspace transfer that cannot run; nothing was written.
 */
final class WorkspaceTransferRefused extends \RuntimeException {}
