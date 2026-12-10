<?php

declare(strict_types=1);

namespace Drupal\bb_core\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Ticket\ReadyToTestLabel;

/**
 * Sets and clears the `ready-to-test` label.
 */
final class ReadyToTestHooks {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ReadyToTestLabel $label,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert() for bb_comment.
   *
   * A testing instruction, always published on insert, makes the ticket
   * ready to test.
   */
  #[Hook('bb_comment_insert')]
  public function commentInsert(BbCommentInterface $comment): void {
    if ($comment->get('type')->value !== 'testing_instruction') {
      return;
    }
    $ticket = $this->entityTypeManager->getStorage('bb_ticket')->load($comment->getTicketId() ?? 0);
    if ($ticket instanceof BbTicketInterface && $this->label->add($ticket)) {
      $ticket->save();
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for bb_ticket.
   *
   * Any state change except into review ends the readiness, in the same save.
   */
  #[Hook('bb_ticket_presave')]
  public function ticketPresave(BbTicketInterface $ticket): void {
    $original = $ticket->getOriginal();
    $state = $ticket->get('state')->value;
    if ($original instanceof BbTicketInterface && $state !== 'review' && $state !== $original->get('state')->value) {
      $this->label->remove($ticket);
    }
  }

}
