<?php

declare(strict_types=1);

namespace Drupal\bb_core\Ticket;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Which comments of a ticket a newer one replaced, for the current user.
 *
 * A successor the reader may not see replaces nothing, so the old text never
 * disappears without its newer version.
 */
final class CommentReplacements {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The direct successor of every replaced comment of the ticket.
   *
   * @return array<int, int>
   *   Successor comment ids, keyed by the id of the comment they replaced.
   */
  public function successors(int $ticket_id): array {
    /** @var list<array<string, int|string>> $rows */
    $rows = $this->entityTypeManager->getStorage('bb_comment')->getAggregateQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket_id)
      ->exists('replaces')
      ->groupBy('replaces')
      ->groupBy('id')
      ->execute();
    $successors = [];
    foreach ($rows as $row) {
      $successors[(int) $row['replaces']] = (int) $row['id'];
    }
    return $successors;
  }

}
