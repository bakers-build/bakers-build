<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

/**
 * Lists only threads of projects the requesting account may view.
 */
final class BbThreadQueryAccessHandler extends BbReadableParentQueryAccessHandler {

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
