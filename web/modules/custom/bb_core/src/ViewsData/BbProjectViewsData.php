<?php

declare(strict_types=1);

namespace Drupal\bb_core\ViewsData;

use Drupal\views\EntityViewsData;

/**
 * Views data for projects: the group and team filters offer one workspace.
 */
final class BbProjectViewsData extends EntityViewsData {

  /**
   * {@inheritdoc}
   */
  public function getViewsData(): array {
    $data = parent::getViewsData();
    foreach ([
      ['bb_project', 'group_id', 'bb_group'],
      ['bb_project__teams', 'teams_target_id', 'bb_team'],
    ] as [$table, $column, $target]) {
      $data[$table][$column]['filter'] = [
        'id' => 'bb_workspace_entity',
        'target_entity_type' => $target,
      ] + $data[$table][$column]['filter'];
    }
    return $data;
  }

}
