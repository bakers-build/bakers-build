<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Access\MachineVisibilityExport;

/**
 * Keeps the private-network visibility file current.
 *
 * Every entity that machine visibility or a block is computed from marks the
 * file stale; cron rewrites it as the safety net for changes made elsewhere.
 */
final class MachineVisibilityExportHooks {

  /**
   * The fields that decide visibility or network, for types saved for others.
   *
   * A runner's heartbeat saves its machine and itself every few seconds.
   */
  private const FIELDS = [
    'bb_machine' => ['host_key', 'owner_user_id'],
    'bb_conductor' => ['machine', 'project_id'],
    'bb_project' => ['group_id'],
    'bb_group' => ['workspace_id'],
    'bb_workspace' => ['vpn_login_server'],
  ];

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
  #[Hook('bb_machine_delete')]
  #[Hook('bb_conductor_insert')]
  #[Hook('bb_conductor_delete')]
  #[Hook('bb_project_delete')]
  #[Hook('bb_group_delete')]
  #[Hook('bb_workspace_delete')]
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
   * Marks the file stale when a deciding field changed.
   */
  #[Hook('bb_machine_update')]
  #[Hook('bb_conductor_update')]
  #[Hook('bb_project_update')]
  #[Hook('bb_group_update')]
  #[Hook('bb_workspace_update')]
  public function markIfChanged(ContentEntityInterface $entity): void {
    $original = $entity->getOriginal();
    foreach (self::FIELDS[$entity->getEntityTypeId()] as $field) {
      if ($entity->hasField($field) && ($original === NULL || !$entity->get($field)->equals($original->get($field)))) {
        $this->export->markChanged();
        return;
      }
    }
  }

  /**
   * Rewrites the file.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->export->write();
  }

}
