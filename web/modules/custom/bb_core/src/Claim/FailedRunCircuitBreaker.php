<?php

declare(strict_types=1);

namespace Drupal\bb_core\Claim;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Run\TicketRetry;

/**
 * Spaces out the re-claims of a ticket whose runs keep failing.
 *
 * The failed-run re-claim circuit breaker: the conductor terminalises a dead
 * run to `failed` at once, which frees the ticket, so without a wait a broken
 * setup would re-claim and re-fail every tick. From the MIN_FAILURES-th
 * consecutive `failed` run (newest first) the next claim waits FIRST_DELAY
 * after the newest of them, doubling per further failure up to MAX_DELAY. A
 * burst of failures during a short outage therefore costs minutes, not hours,
 * while a setup that keeps failing settles at one attempt per MAX_DELAY.
 * Self-healing: once the wait elapses the ticket is claimable again, and a
 * non-failed run resets the count. A member's Retry lifts it at once: only
 * runs changed after the request count.
 *
 * Split out of TicketClaimService so the claim service stays under the phpmd
 * class-complexity budget. The thresholds are fixed constants.
 */
final class FailedRunCircuitBreaker {

  public const MIN_FAILURES = 3;
  public const FIRST_DELAY = 240;
  public const MAX_DELAY = 7200;

  /**
   * Consecutive failures past which the delay stays at MAX_DELAY.
   */
  private const COUNTED_RUNS = 8;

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
    return $this->retryAt($ticket) > $this->time->getRequestTime();
  }

  /**
   * When the ticket may be claimed again after consecutive failed runs.
   *
   * @return int|null
   *   The instant the wait ends, or NULL below MIN_FAILURES; it may lie in the
   *   past once the wait has elapsed.
   */
  public function retryAt(BbTicketInterface $ticket): ?int {
    $storage = $this->entityTypeManager->getStorage('bb_run');
    // The most recent runs of this ticket, newest first.
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('ticket_id', $ticket->id())
      ->sort('changed', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, self::COUNTED_RUNS);
    // A retry request wipes the slate: earlier failures no longer count.
    $requested_at = $this->ticketRetry->requestedAt($ticket);
    if ($requested_at !== NULL) {
      $query->condition('changed', $requested_at, '>');
    }
    $runs = $storage->loadMultiple($query->execute());
    $failures = 0;
    $newest_changed = 0;
    // loadMultiple() keeps the query's order.
    foreach ($runs as $run) {
      // A non-failed run ends the streak: the ticket made progress since.
      if (!$run instanceof BbRunInterface || $run->getRunState() !== 'failed') {
        break;
      }
      $failures++;
      $newest_changed = max($newest_changed, (int) $run->get('changed')->value);
    }
    if ($failures < self::MIN_FAILURES) {
      return NULL;
    }
    return $newest_changed + min(self::MAX_DELAY, self::FIRST_DELAY * 2 ** ($failures - self::MIN_FAILURES));
  }

}
