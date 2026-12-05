<?php

declare(strict_types=1);

namespace Drupal\bb_ticket_trigger\WorkspaceTransfer;

use Drupal\bb_core\Workspace\Transfer\ScopeColumnStep;

/**
 * Moves the ticket triggers; their templates, projects and actors move too.
 */
final class TriggerStep extends ScopeColumnStep {

  /**
   * {@inheritdoc}
   */
  protected function entityTypeId(): string {
    return 'bb_ticket_trigger';
  }

  /**
   * {@inheritdoc}
   */
  protected function kind(): string {
    return (string) $this->t('Ticket triggers');
  }

}
