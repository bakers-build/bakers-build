<?php

declare(strict_types=1);

namespace Drupal\bb_track\Access;

use Drupal\bb_core\Access\BbReadableParentQueryAccessHandler;

/**
 * Restricts billing accounts to the requesting account's readable projects.
 */
final class AccountQueryAccessHandler extends BbReadableParentQueryAccessHandler {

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
