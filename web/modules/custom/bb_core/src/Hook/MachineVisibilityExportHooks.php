<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Access\MachineVisibilityExport;

/**
 * Keeps the private-network visibility file current.
 *
 * Every entity that machine visibility or a block is computed from marks the
 * file stale; cron rewrites it as the safety net for changes made elsewhere.
 */
final class MachineVisibilityExportHooks {

  public function __construct(
    private readonly MachineVisibilityExport $export,
  ) {}

  /**
   * Marks the file stale when visibility or a block may have changed.
   */
  #[Hook('og_membership_insert')]
  #[Hook('og_membership_update')]
  #[Hook('og_membership_delete')]
  #[Hook('bb_machine_insert')]
  #[Hook('bb_machine_update')]
  #[Hook('bb_machine_delete')]
  #[Hook('bb_team_insert')]
  #[Hook('bb_team_update')]
  #[Hook('bb_team_delete')]
  #[Hook('user_insert')]
  #[Hook('user_update')]
  #[Hook('user_delete')]
  public function markChanged(): void {
    $this->export->markChanged();
  }

  /**
   * Rewrites the file.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->export->write();
  }

}
