<?php

declare(strict_types=1);

namespace Drupal\bb_core\Workspace\Transfer\Step;

use Drupal\bb_core\Workspace\Transfer\ScopeColumnStep;

/**
 * Moves the workspace-wide ticket templates.
 *
 * Project templates follow their project; their terms are remapped by the
 * term step.
 */
final class TemplateStep extends ScopeColumnStep {

  /**
   * {@inheritdoc}
   */
  protected function entityTypeId(): string {
    return 'bb_ticket_template';
  }

  /**
   * {@inheritdoc}
   */
  protected function kind(): string {
    return (string) $this->t('Ticket templates');
  }

}
