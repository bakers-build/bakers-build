<?php

declare(strict_types=1);

namespace Drupal\bb_core\Run;

use Drupal\bb_core\Claim\TicketStallReason;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A ticket's run dot: red for a run problem, green while a run runs.
 *
 * One rule for the list row and the ticket header. A run problem is the
 * reason the runner line shows in red; it wins over a running run. Every
 * other ticket, in review or waiting, carries no dot.
 */
final class RunSign {

  /**
   * The dot's tone: `attention`, `running`, or NULL for no dot.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param \Drupal\bb_core\Run\RunSummary|null $runs
   *   Its runs as the reader sees them.
   */
  public static function tone(BbTicketInterface $ticket, ?RunSummary $runs): ?string {
    if ($ticket->isClosed()) {
      return NULL;
    }
    if (self::problem($ticket) !== NULL) {
      return 'attention';
    }
    return $runs?->latestState === 'running' ? 'running' : NULL;
  }

  /**
   * The run or runner problem of an open ticket, NULL without one.
   *
   * @return string|null
   *   A runner no-access or failing stall reason, or the health reason
   *   `run_stalled`, `conductor_offline` or `run_failed`.
   */
  public static function problem(BbTicketInterface $ticket): ?string {
    if ($ticket->isClosed()) {
      return NULL;
    }
    $stall = (string) $ticket->get('stall_reason')->value;
    if (in_array($stall, ['conductor no access', 'failing'], TRUE)) {
      return $stall;
    }
    $health = (string) $ticket->get('health_reason')->value;
    return in_array($health, ['run_stalled', 'conductor_offline', 'run_failed'], TRUE) ? $health : NULL;
  }

  /**
   * The problem as the runner line words it: "stalled 8 h", "offline".
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param int $now
   *   The request time.
   */
  public static function reason(BbTicketInterface $ticket, int $now): ?string {
    $problem = self::problem($ticket);
    return match ($problem) {
      NULL => NULL,
      'run_stalled' => (string) new TranslatableMarkup('stalled @count h', ['@count' => self::stalledHours($ticket, $now)]),
      'conductor_offline' => (string) new TranslatableMarkup('offline'),
      'run_failed' => (string) new TranslatableMarkup('failed'),
      default => TicketStallReason::label($problem),
    };
  }

  /**
   * A health problem as the ticket header words it: "Run stalled 8 h".
   *
   * NULL for a stall reason too: the header's stall badge already names it.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param int $now
   *   The request time.
   */
  public static function headline(BbTicketInterface $ticket, int $now): ?string {
    return match (self::problem($ticket)) {
      'run_stalled' => (string) new TranslatableMarkup('Run stalled @count h', ['@count' => self::stalledHours($ticket, $now)]),
      'conductor_offline' => (string) new TranslatableMarkup('Runner offline'),
      'run_failed' => (string) new TranslatableMarkup('Run failed'),
      default => NULL,
    };
  }

  /**
   * Whole hours since the ticket's health last moved.
   */
  private static function stalledHours(BbTicketInterface $ticket, int $now): int {
    return intdiv(max(0, $now - (int) $ticket->get('health_moved')->value), 3600);
  }

}
