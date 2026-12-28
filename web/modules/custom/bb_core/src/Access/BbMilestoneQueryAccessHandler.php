<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

/**
 * Restricts milestones to the requesting account's readable projects.
 */
final class BbMilestoneQueryAccessHandler extends BbReadableParentQueryAccessHandler {

  /**
   * {@inheritdoc}
   */
  protected function parentType(): string {
    return 'bb_project';
  }

  /**
   * {@inheritdoc}
   */
  protected function parentField(): string {
    return 'project_id';
  }

}
