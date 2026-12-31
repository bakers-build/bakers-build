<?php

declare(strict_types=1);

namespace Drupal\bb_change_log\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_change_log\ChangeLog;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;

/**
 * Logs what cache tags cannot tell: added, deleted and moved entities.
 */
final class ChangeLogHooks {

  public function __construct(
    private readonly ChangeLog $log,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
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
   * Logs a move between projects, or the reviews a new assignee may now read.
   *
   * A moved ticket is deleted for the old project and added to the new one; its
   * comments are not listed, because a client reads them with the ticket.
   */
  #[Hook('bb_ticket_update')]
  public function ticketUpdated(BbTicketInterface $ticket): void {
    $original = $ticket->getOriginal();
    if (!$original instanceof BbTicketInterface) {
      return;
    }
    if ($original->getProjectId() !== $ticket->getProjectId()) {
      $this->log->deleted($original);
      $this->log->added($ticket);
      return;
    }
    if ((int) $original->get('assignee_user_id')->target_id === (int) $ticket->get('assignee_user_id')->target_id) {
      return;
    }
    $reviews = $this->entityTypeManager->getStorage('bb_comment')->getQuery()
      ->accessCheck(FALSE)
      ->condition('ticket_id', $ticket->id())
      ->condition('review_state', ['submitted', 'rejected'], 'IN')
      ->execute();
    if ($reviews !== []) {
      $this->log->changed('bb_comment', array_values(array_map('intval', $reviews)));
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
