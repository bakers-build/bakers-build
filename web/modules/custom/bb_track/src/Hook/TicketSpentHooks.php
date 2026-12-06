<?php

declare(strict_types=1);

namespace Drupal\bb_track\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Time\BbDate;

/**
 * The ticket inspector's Spent row: the time logged against the ticket.
 */
final class TicketSpentHooks {

  /**
   * Constructs the hook.
   */
  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private BbDate $date,
  ) {}

  /**
   * Implements hook_bb_ticket_inspector_rows_alter().
   *
   * The unvoided worklogs of the ticket the reader may view, summed.
   *
   * @param array<string, array<string, mixed>> $rows
   *   The rows keyed by field.
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   */
  #[Hook('bb_ticket_inspector_rows_alter')]
  public function spent(array &$rows, BbTicketInterface $ticket): void {
    if (!isset($rows['time_spent']) || $ticket->isNew()) {
      return;
    }
    $result = $this->entityTypeManager->getStorage('bb_track_worklog')->getAggregateQuery()
      ->accessCheck(TRUE)
      ->condition('ticket_id', $ticket->id())
      ->condition('voided', 1, '<>')
      ->aggregate('duration_seconds', 'SUM')
      ->execute();
    $seconds = (int) ($result[0]['duration_seconds_sum'] ?? 0);
    $rows['time_spent']['cells']['value'] = $seconds > 0
      ? ['kind' => 'text', 'value' => $this->date->duration($seconds)]
      : ['kind' => 'text', 'value' => '—', 'emphasis' => 'faint'];
  }

}
