<?php

declare(strict_types=1);

namespace Drupal\bb_change_log\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_change_log\ChangeLog;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Logs what cache tags cannot tell: added, deleted and moved entities.
 */
final class ChangeLogHooks {

  public function __construct(private readonly ChangeLog $log) {
  }

  /**
   * Logs a new entity.
   */
  #[Hook('bb_ticket_insert')]
  #[Hook('bb_run_insert')]
  #[Hook('bb_thread_insert')]
  #[Hook('bb_comment_insert')]
  public function inserted(ContentEntityInterface $entity): void {
    $this->log->added($entity);
  }

  /**
   * Logs a deleted entity, but not that a private review existed.
   */
  #[Hook('bb_ticket_delete')]
  #[Hook('bb_run_delete')]
  #[Hook('bb_thread_delete')]
  #[Hook('bb_comment_delete')]
  public function deleted(ContentEntityInterface $entity): void {
    if ($entity instanceof BbCommentInterface && !$entity->isPublished()) {
      return;
    }
    $this->log->deleted($entity);
  }

  /**
   * A moved ticket is deleted for the old project and added to the new one.
   */
  #[Hook('bb_ticket_update')]
  public function ticketUpdated(BbTicketInterface $ticket): void {
    $original = $ticket->getOriginal();
    if ($original instanceof BbTicketInterface && $original->getProjectId() !== $ticket->getProjectId()) {
      $this->log->deleted($original);
      $this->log->added($ticket);
    }
  }

  /**
   * Removes old entries.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->log->purge();
  }

}
