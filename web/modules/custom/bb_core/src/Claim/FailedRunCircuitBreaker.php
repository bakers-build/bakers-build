<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\TicketRetry;

/**
 * Spaces out and then stops the re-claims of a ticket whose runs keep failing.
 *
 * The failed-run re-claim circuit breaker: the conductor terminalises a dead
 * run to `failed` at once, which frees the ticket, so without a wait a broken
 * setup would re-claim and re-fail every tick. After consecutive `failed` runs
 * (newest first) the next claim waits DELAYS[count] after the newest of them;
 * from STOP_AFTER failures the ticket stays parked. A short outage therefore
 * heals within minutes, while a setup that keeps failing stops after three
 * attempts until someone fixes it. A non-failed run ends the streak, and a
 * member's Retry or Restart lifts it at once: only runs changed after a retry
 * request count, and a cancelled run is not failed.
 *
 * Split out of TicketClaimService so the claim service stays under the phpmd
 * class-complexity budget. The thresholds are fixed constants.
 */
final class FailedRunCircuitBreaker {

  /**
   * The wait after the newest failure, in seconds, by consecutive failures.
   */
  public const DELAYS = [1 => 120, 2 => 600];

  /**
   * Consecutive failures that park the ticket until a person restarts it.
   */
  public const STOP_AFTER = 3;

  /**
   * Constructs a FailedRunCircuitBreaker.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, used to query the ticket's runs.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service, used to compare the retry instant with now.
   * @param \Drupal\bb_core\Run\TicketRetry $ticketRetry
   *   A member's retry request; only runs changed after it count.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly TicketRetry $ticketRetry,
  ) {
  }

  /**
   * Throws when the ticket is parked by the failed-run circuit breaker.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket to check.
   *
   * @throws \Drupal\bb_core\Claim\ClaimConflictException
   *   Thrown while the ticket waits after repeated failed runs.
   */
  public function assertClaimable(BbTicketInterface $ticket): void {
    if ($this->isTripped($ticket)) {
      throw new ClaimConflictException('claim_conflict: ticket parked after repeated failed runs.');
    }
  }

  /**
   * Whether the ticket is parked by the failed-run circuit breaker.
   */
  public function isTripped(BbTicketInterface $ticket): bool {
    [$failures, $newest] = $this->streak($ticket);
    return $failures >= self::STOP_AFTER
      || ($failures > 0 && $newest + self::DELAYS[$failures] > $this->time->getRequestTime());
  }

  /**
   * When a ticket waiting after one or two failed runs may be claimed again.
   *
   * @return int|null
   *   The instant the wait ends, possibly past; NULL without failures or once
   *   the ticket is stopped.
   */
  public function retryAt(BbTicketInterface $ticket): ?int {
    [$failures, $newest] = $this->streak($ticket);
    return isset(self::DELAYS[$failures]) ? $newest + self::DELAYS[$failures] : NULL;
  }

  /**
   * The ticket's consecutive failed runs, newest first, and the newest change.
   *
   * @return array{int, int}
   *   The count, capped at STOP_AFTER, and the newest failure's `changed`.
   */
  private function streak(BbTicketInterface $ticket): array {
    $storage = $this->entityTypeManager->getStorage('bb_run');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('ticket_id', $ticket->id())
      ->sort('changed', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, self::STOP_AFTER);
    // A retry request wipes the slate: earlier failures no longer count.
    $requested_at = $this->ticketRetry->requestedAt($ticket);
    if ($requested_at !== NULL) {
      $query->condition('changed', $requested_at, '>');
    }
    $failures = 0;
    $newest = 0;
    // loadMultiple() keeps the query's order.
    foreach ($storage->loadMultiple($query->execute()) as $run) {
      // A non-failed run ends the streak: the ticket made progress since.
      if (!$run instanceof BbRunInterface || $run->getRunState() !== 'failed') {
        break;
      }
      $failures++;
      $newest = max($newest, (int) $run->get('changed')->value);
    }
    return [$failures, $newest];
  }

}
